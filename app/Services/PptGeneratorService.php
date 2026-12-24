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
        protected WhoGrowthChartService $whoChartService,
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

    public function normalizeCustomFileBaseName(?string $rawName): ?string
    {
        $name = trim((string) $rawName);
        if ($name === '') {
            return null;
        }

        $name = (string) preg_replace('/(?:\.pptx)+$/i', '', $name);
        $name = (string) preg_replace('/[\/\\\\:*?"<>|%]+/u', ' ', $name);
        $name = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $name);
        $name = (string) preg_replace('/\s+/u', ' ', $name);
        $name = trim($name, ' .');

        if ($name === '') {
            return null;
        }

        $name = trim(Str::limit($name, 120, ''), ' .');

        return $name !== '' ? $name : null;
    }

    public function sanitizeExportFileName(?string $rawName): ?string
    {
        $base = $this->normalizeCustomFileBaseName($rawName);

        return $base !== null ? $base.'.pptx' : null;
    }

    public function generateForSoapRecord(
        SoapRecord $soapRecord,
        User $actor,
        ?PptTemplate $template = null,
        ?string $customFileName = null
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

        $slotTypes = ['lab_blood_image', 'lab_urine_image', 'ekg_image', 'cxr_image', 'physical_exam_image'];
        $imagePaths = [];
        $urineImgEntry = null;

        foreach ($soapRecord->attachments as $attachment) {
            if ($attachment->include_in_ppt && $attachment->isImage() && Storage::disk('local')->exists($attachment->stored_path)) {
                $entry = [
                    'path' => Storage::disk('local')->path($attachment->stored_path),
                    'caption' => $attachment->original_name,
                    'slot' => in_array($attachment->attachment_type, $slotTypes, true) ? $attachment->attachment_type : null,
                ];
                $imagePaths[] = $entry;
                if ($attachment->attachment_type === 'lab_urine_image') {
                    $urineImgEntry = $entry;
                }
            }
        }

        if ($urineImgEntry !== null) {
            $imagePaths[] = [
                'path' => $urineImgEntry['path'],
                'caption' => $urineImgEntry['caption'],
                'slot' => 'lab_urine_image_2',
            ];
        }

        $tempWhoDir = null;
        $isPediatric = $template->slide_count === 24 || str_contains((string) $template->file_path, 'pediatri');
        if ($isPediatric) {
            $tempWhoDir = storage_path('app/private/temp_who_'.uniqid());
            $ped = is_array($soapRecord->detail?->morning_report_structured_json['pediatric'] ?? null)
                ? $soapRecord->detail->morning_report_structured_json['pediatric']
                : [];
            $whoMeta = $this->resolvePediatricGrowthMeta($soapRecord, $ped);
            $chartPaths = $this->whoChartService->renderChartImages(
                $tempWhoDir,
                $whoMeta['gender'],
                $whoMeta['age_years'],
                $whoMeta['age_months'],
                $whoMeta['age_days'],
                $whoMeta['weight_kg'],
                $whoMeta['height_cm']
            );
            $imagePaths[] = ['path' => $chartPaths['bb_u'], 'caption' => 'Kurva WHO BB/U', 'slot' => 'who_bb_u_chart'];
            $imagePaths[] = ['path' => $chartPaths['pb_u'], 'caption' => 'Kurva WHO PB/U', 'slot' => 'who_pb_u_chart'];
            $imagePaths[] = ['path' => $chartPaths['bb_pb'], 'caption' => 'Kurva WHO BB/PB', 'slot' => 'who_bb_pb_chart'];
        }

        $resolvedCustomName = $this->sanitizeExportFileName($customFileName ?? $soapRecord->preferred_ppt_filename);

        if ($resolvedCustomName !== null) {
            $fileName = $resolvedCustomName;
            $storageSlug = Str::slug(pathinfo($resolvedCustomName, PATHINFO_FILENAME));
            if ($storageSlug === '') {
                $storageSlug = 'morning-report';
            }
            $relativeExportPath = sprintf(
                'ppt_exports/%s-%s-%s.pptx',
                Str::limit($storageSlug, 80, ''),
                now()->format('YmdHis'),
                Str::lower(Str::random(4))
            );
        } else {
            $safeMrn = Str::slug((string) ($soapRecord->patient?->medical_record_number ?? 'pasien'));
            $fileName = sprintf(
                'MorningReport-%s-%s-%s.pptx',
                $soapRecord->soap_code,
                $safeMrn,
                now()->format('YmdHis')
            );
            $relativeExportPath = 'ppt_exports/'.$fileName;
        }

        $absoluteExportPath = Storage::disk('local')->path($relativeExportPath);

        try {
            $result = $this->generateFromData($templateAbsPath, $absoluteExportPath, $placeholders, $imagePaths);
        } finally {
            if ($tempWhoDir !== null && is_dir($tempWhoDir)) {
                $files = glob($tempWhoDir.'/*');
                if (is_array($files)) {
                    foreach ($files as $f) {
                        @unlink($f);
                    }
                }
                @rmdir($tempWhoDir);
            }
        }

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

        if (! array_key_exists('exam_date_day_short', $placeholders) && array_key_exists('exam_date_short', $placeholders)) {
            $placeholders['exam_date_day_short'] = $placeholders['exam_date_short'];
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

        $orDash = fn (mixed $val): string => ($text = $this->flattenStructuredText($val)) !== '' ? $text : '-';
        $isBlankText = function (mixed $val): bool {
            $t = $this->flattenStructuredText($val);

            return $t === '' || $t === '-' || str_starts_with($t, '[Belum terisi');
        };
        $preferMr = function (string $key, mixed $fallback) use ($mr, $orDash, $isBlankText): string {
            $mrVal = $this->flattenStructuredText($mr[$key] ?? null);

            return ! $isBlankText($mrVal) ? $mrVal : $orDash($fallback);
        };
        $pickNonEmpty = function (mixed $primary, mixed $fallback) use ($orDash, $isBlankText): string {
            $primaryText = $this->flattenStructuredText($primary);

            return ! $isBlankText($primaryText) ? $primaryText : $orDash($fallback);
        };
        $normalizeDx = static function (mixed $val) use ($isBlankText): array {
            if (is_array($val)) {
                return $val;
            }
            if (is_string($val) && ! $isBlankText($val)) {
                return ['name' => trim($val)];
            }

            return [];
        };

        $dxPrimary = $normalizeDx($mr['dx_primary'] ?? null);
        $dxSec1 = $normalizeDx($mr['dx_secondary_1'] ?? null);
        $dxSec2 = $normalizeDx($mr['dx_secondary_2'] ?? null);
        $dxSec3 = $normalizeDx($mr['dx_secondary_3'] ?? null);
        $dxComp = $normalizeDx($mr['dx_complication'] ?? null);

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

        $chiefComplaintVal = $orDash($detail?->chief_complaint);
        $hpiVal = $preferMr('hpi', $detail?->history_of_present_illness);
        $hospRaw = trim((string) ($detail?->hospitalization_history ?? ''));
        $isNegativeHosp = $hospRaw === '' || (bool) preg_match('/^(gapernah|ga\s*pernah|tidak\s*pernah|tdk\s*pernah|belum\s*pernah|tidak\s*ada|disangkal|-)$/i', $hospRaw);
        $pmhVal = $orDash(trim(implode("\n", array_filter([
            $detail?->past_medical_history,
            ! $isNegativeHosp ? 'Riwayat MRS: '.$hospRaw : null,
        ]))));
        $familyVal = $orDash($detail?->family_history);
        $medVal = $orDash($detail?->medication_history);
        $allergyVal = $orDash($detail?->allergy_history);
        $socialVal = $orDash($detail?->social_history);

        $headNeckVal = $orDash($detail?->exam_head_neck ?: $detail?->physical_examination);
        $thoraxVal = $orDash($detail?->exam_thorax);
        $abdomenVal = $orDash($detail?->exam_abdomen);
        $extremitiesVal = $orDash($detail?->exam_extremities);

        $labBloodSummaryVal = $orDash($detail?->lab_blood ?: ($mr['lab_blood_summary'] ?? null));
        $labChemSummaryVal = $preferMr('lab_chemistry_summary', '-');
        $labBloodImpressionVal = $preferMr('lab_blood_impression', $detail?->supporting_examination);
        $labUrineSummaryVal = $orDash($detail?->lab_urine ?: ($mr['lab_urine_summary'] ?? null));
        $labUrineImpressionVal = $preferMr('lab_urine_impression', '-');
        $ekgVal = $orDash($detail?->ekg_findings);
        $cxrVal = $orDash($detail?->cxr_findings);

        $rpsSplit = $this->formatRpsBulletsForProblemTables($hpiVal);
        $autoProblemSubj1 = "KU : {$chiefComplaintVal}\nRPS :\n{$rpsSplit['part1']}";

        $bpStr = trim((string) ($detail?->blood_pressure ?? ''));
        $hrStr = trim((string) ($detail?->heart_rate ?? ''));
        $rrStr = trim((string) ($detail?->respiratory_rate ?? ''));
        $spo2Str = trim((string) ($detail?->oxygen_saturation ?? ''));
        $tempStr = trim((string) ($detail?->temperature ?? ''));

        $ttvLines = array_filter([
            $bpStr !== '' ? '  •  TD : '.(str_contains(strtolower($bpStr), 'mmhg') ? $bpStr : $bpStr.' mmHg') : null,
            $hrStr !== '' ? '  •  Nadi : '.(preg_match('/x\s*\/\s*m/i', $hrStr) ? $hrStr : $hrStr.'x/menit') : null,
            $rrStr !== '' ? '  •  RR : '.(preg_match('/x\s*\/\s*m/i', $rrStr) ? $rrStr : $rrStr.'x/menit') : null,
            $spo2Str !== '' ? '  •  SpO2 : '.(str_contains($spo2Str, '%') ? $spo2Str : $spo2Str.'%') : null,
            $tempStr !== '' ? '  •  Suhu : '.(preg_match('/°\s*C|C$/i', $tempStr) ? $tempStr : $tempStr.'°C') : null,
        ]);

        $abnormalHeadNeck = $this->extractAbnormalPhysicalFindings('head_neck', $headNeckVal);
        $abnormalThorax = $this->extractAbnormalPhysicalFindings('thorax', $thoraxVal);
        $abnormalAbdomen = $this->extractAbnormalPhysicalFindings('abdomen', $abdomenVal);
        $abnormalExtremities = $this->extractAbnormalPhysicalFindings('extremities', $extremitiesVal);

        $physExamLines = array_filter([
            $abnormalHeadNeck !== '' ? "Kepala / Leher → {$abnormalHeadNeck}" : null,
            $abnormalThorax !== '' ? "Thorax → {$abnormalThorax}" : null,
            $abnormalAbdomen !== '' ? "Abdomen → {$abnormalAbdomen}" : null,
            $abnormalExtremities !== '' ? "Ekstremitas → {$abnormalExtremities}" : null,
        ]);

        $labSplit = $labBloodImpressionVal !== '-'
            ? $this->splitLabBloodImpression($labBloodImpressionVal)
            : ['slide10' => '', 'slide11' => ''];

        $slide10LabBlock = null;
        if ($labSplit['slide10'] !== '') {
            $slide10LabBlock = "Lab darah: {$labSplit['slide10']}";
        } elseif ($labBloodSummaryVal !== '-') {
            $slide10LabBlock = "Lab darah:\n{$labBloodSummaryVal}";
        }

        $obj1Blocks = array_filter([
            implode("\n", array_filter([
                "Keadaan Umum : {$orDash($detail?->general_condition)}",
                "GCS : {$orDash($detail?->gcs)}",
                $ttvLines !== [] ? "TTV\n".implode("\n", $ttvLines) : null,
            ])),
            $physExamLines !== [] ? implode("\n", $physExamLines) : null,
            $slide10LabBlock,
        ]);
        $autoProblemObj1 = implode("\n\n", $obj1Blocks);

        $obj2Parts = array_filter([
            $labSplit['slide11'] !== '' ? "Lab darah (lanjutan):\n{$labSplit['slide11']}" : null,
            $labUrineImpressionVal !== '-'
                ? "Lab Urine: {$labUrineImpressionVal}"
                : ($labUrineSummaryVal !== '-' ? "Lab Urine:\n{$labUrineSummaryVal}" : null),
            $ekgVal !== '-' ? "EKG:\n{$ekgVal}" : null,
            $cxrVal !== '-' ? "CXR:\n{$cxrVal}" : null,
        ]);
        $autoProblemObj2 = implode("\n\n", $obj2Parts);

        $subj2Lines = array_filter([
            $rpsSplit['part2'] !== '' ? $rpsSplit['part2'] : null,
            "RPD : {$pmhVal}",
            "RPK : {$familyVal}",
            "RPO : {$medVal}",
            "R. Alergi : {$allergyVal}",
            "R. Sosial : {$socialVal}",
        ]);
        $autoProblemSubj2 = implode("\n", $subj2Lines);

        $mrSubj1 = $this->flattenStructuredText($mr['problem_id_subjective_1'] ?? null);
        $problemSubj1 = (! $isBlankText($mrSubj1) && (str_contains($mrSubj1, 'KU') || str_contains($mrSubj1, 'RPS')))
            ? $mrSubj1
            : $autoProblemSubj1;

        $mrObj1 = $this->flattenStructuredText($mr['problem_id_objective_1'] ?? null);
        $problemObj1 = (! $isBlankText($mrObj1) && (str_contains($mrObj1, 'TTV') || str_contains($mrObj1, 'GCS') || str_contains($mrObj1, 'TD')))
            ? $mrObj1
            : $autoProblemObj1;

        $mrSubj2 = $this->flattenStructuredText($mr['problem_id_subjective_2'] ?? null);
        $problemSubj2 = (! $isBlankText($mrSubj2) && str_contains($mrSubj2, 'RPD'))
            ? $mrSubj2
            : $autoProblemSubj2;

        $mrObj2 = $this->flattenStructuredText($mr['problem_id_objective_2'] ?? null);
        $problemObj2 = ! $isBlankText($mrObj2) ? $mrObj2 : $autoProblemObj2;

        $tempProblemRaw = $pickNonEmpty(
            $detail?->temporary_problem_list,
            $pickNonEmpty($mr['temporary_problem_list'] ?? null, $detail?->medical_problems)
        );
        $tempProblemSplit = $this->splitProblemListAcrossSlides($tempProblemRaw === '-' ? '' : $tempProblemRaw);

        $permFallback = trim(implode("\n", array_filter(array_merge(
            [trim((string) ($detail?->diagnosis ?? ''))],
            $secondaryLines,
            $compLines
        ))));
        $permProblemRaw = $pickNonEmpty(
            $detail?->permanent_problem_list,
            $pickNonEmpty($mr['permanent_problem_list'] ?? null, $permFallback)
        );
        $permProblemSplit = $this->splitProblemListAcrossSlides($permProblemRaw === '-' ? '' : $permProblemRaw);

        $examDateObj = $soapRecord->exam_date ?? now();

        $basePlaceholders = [
            'hospital_name' => $hospitalName,
            'report_title' => $reportTitle,
            'soap_code' => $soapRecord->soap_code,
            'department' => $orDash($soapRecord->department),
            'doctor_name' => $orDash($doctor?->full_name_with_title ?? $soapRecord->creator?->name),
            'exam_date' => $examDateObj->translatedFormat('d F Y'),
            'exam_date_short' => $examDateObj->format('d/m/Y'),
            'exam_date_day_short' => $examDateObj->locale('id')->translatedFormat('l, d/m/Y'),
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
            'chief_complaint' => $chiefComplaintVal,
            'complaint_onset' => $orDash($detail?->complaint_onset),
            'complaint_location' => $orDash($detail?->complaint_location),
            'complaint_quality' => $orDash($detail?->complaint_quality),
            'complaint_quantity' => $orDash($detail?->complaint_quantity),
            'complaint_chronology' => $orDash($detail?->complaint_chronology),
            'aggravating_factors' => $orDash($detail?->aggravating_factors),
            'relieving_factors' => $orDash($detail?->relieving_factors),
            'associated_symptoms' => $orDash($detail?->associated_symptoms),
            'hpi' => $this->formatBulletLines($hpiVal, '•   '),
            'pmh' => $this->formatBulletLines($pmhVal, '•   '),
            'hospitalization_history' => $orDash($detail?->hospitalization_history),
            'family_history' => $this->formatBulletLines($familyVal, '•   '),
            'medications' => $this->formatBulletLines($medVal, '•   '),
            'allergies' => $allergyVal,
            'social_history' => $socialVal,

            'general_condition' => $orDash($detail?->general_condition),
            'gcs' => $orDash($detail?->gcs),
            'bp' => $orDash($detail?->blood_pressure),
            'hr' => $orDash($detail?->heart_rate),
            'rr' => $orDash($detail?->respiratory_rate),
            'spo2' => $orDash($detail?->oxygen_saturation),
            'temp' => $orDash($detail?->temperature),
            'vital_signs' => $detail ? $detail->vitalSignsSummary() : '-',
            'physical_exam' => $orDash($detail?->physical_examination ?: $detail?->ai_objective),
            'exam_head_neck' => $this->formatSlide5PhysicalExam('head_neck', $headNeckVal),
            'exam_thorax' => $this->formatSlide5PhysicalExam('thorax', $thoraxVal),
            'exam_abdomen' => $this->formatSlide5PhysicalExam('abdomen', $abdomenVal),
            'exam_extremities' => $this->formatSlide5PhysicalExam('extremities', $extremitiesVal),

            'supporting_exam' => $orDash($detail?->supporting_examination),
            'lab_blood_table' => $orDash($detail?->lab_blood ?: 'Lampiran tabel hasil Darah Lengkap & Kimia Darah belum diunggah.'),
            'lab_blood_summary' => $labBloodSummaryVal,
            'lab_chemistry_summary' => $labChemSummaryVal,
            'lab_blood_impression' => $labBloodImpressionVal,
            'lab_urine_table' => $orDash($detail?->lab_urine ?: 'Lampiran tabel hasil Urinalisa belum diunggah.'),
            'lab_urine_summary' => $labUrineSummaryVal,
            'lab_urine_impression' => $labUrineImpressionVal,
            'ekg_image_note' => $orDash($detail?->ekg_findings ? 'Gambar EKG IGD (lihat catatan interpretasi di sebelah kanan)' : 'Gambar EKG belum diunggah.'),
            'ekg_findings' => $ekgVal,
            'cxr_image_note' => $orDash($detail?->cxr_findings ? 'Foto Thorax / CXR IGD (lihat interpretasi di sebelah kanan)' : 'Foto CXR belum diunggah.'),
            'cxr_findings' => $cxrVal,

            'problem_id_subjective_1' => $problemSubj1,
            'problem_id_objective_1' => $problemObj1,
            'temporary_problem_list' => $tempProblemSplit['part1'],
            'permanent_problem_list' => $permProblemSplit['part1'],
            'problem_id_subjective_2' => $problemSubj2,
            'problem_id_objective_2' => $problemObj2,
            'temporary_problem_list_2' => $tempProblemSplit['part2'],
            'permanent_problem_list_2' => $permProblemSplit['part2'],

            'diagnosis' => $orDash($detail?->diagnosis ?: $detail?->ai_assessment),
            'secondary_diagnoses' => (function () use ($detail, $secondaryLines, $dxSec1, $dxSec2, $dxSec3): string {
                $raw = trim((string) ($detail?->secondary_diagnoses ?? ''));
                if ($raw !== '') {
                    return implode('; ', $secondaryLines !== [] ? $secondaryLines : [$raw]);
                }
                $fromMr = array_values(array_filter([
                    $this->flattenStructuredText($dxSec1['name'] ?? null),
                    $this->flattenStructuredText($dxSec2['name'] ?? null),
                    $this->flattenStructuredText($dxSec3['name'] ?? null),
                ], static fn (string $v): bool => $v !== '' && $v !== '-'));

                return $fromMr !== [] ? implode('; ', $fromMr) : '-';
            })(),
            'complication_diagnoses' => (function () use ($detail, $compLines, $dxComp): string {
                $raw = trim((string) ($detail?->complication_diagnoses ?? ''));
                if ($raw !== '') {
                    return implode('; ', $compLines !== [] ? $compLines : [$raw]);
                }
                $fromMr = $this->flattenStructuredText($dxComp['name'] ?? null);

                return ($fromMr !== '' && $fromMr !== '-') ? $fromMr : '-';
            })(),
            'differential_diagnosis' => $orDash($detail?->differential_diagnosis),
            'medical_problems' => $orDash($detail?->medical_problems),
            'diagnostic_plan' => $defaultPdx,
            'therapy' => $orDash($detail?->therapy ?: $detail?->ai_planning),
            'medication_plan' => $orDash($detail?->medication_plan),
            'education' => $defaultEdu,
            'follow_up' => $orDash($detail?->follow_up_plan),
            'morning_report_narrative' => $orDash($soapRecord->approved_narrative ?: $soapRecord->ai_generated_narrative),

            'dx_primary_name' => $pickNonEmpty($dxPrimary['name'] ?? null, $detail?->diagnosis),
            'dx_primary_pdx' => $pickNonEmpty($dxPrimary['pdx'] ?? null, $defaultPdx),
            'dx_primary_ptx' => $pickNonEmpty($dxPrimary['ptx'] ?? null, $defaultPtx),
            'dx_primary_pmx' => $pickNonEmpty($dxPrimary['pmx'] ?? null, $defaultPmx),
            'dx_primary_edu' => $pickNonEmpty($dxPrimary['education'] ?? null, $defaultEdu),

            'dx_secondary_1_name' => $pickNonEmpty($dxSec1['name'] ?? null, $secondaryLines[0] ?? '-'),
            'dx_secondary_1_pdx' => $pickNonEmpty($dxSec1['pdx'] ?? null, '-'),
            'dx_secondary_1_ptx' => $pickNonEmpty($dxSec1['ptx'] ?? null, '-'),
            'dx_secondary_1_pmx' => $pickNonEmpty($dxSec1['pmx'] ?? null, '-'),
            'dx_secondary_1_edu' => $pickNonEmpty($dxSec1['education'] ?? null, '-'),

            'dx_secondary_2_name' => $pickNonEmpty($dxSec2['name'] ?? null, $secondaryLines[1] ?? '-'),
            'dx_secondary_2_pdx' => $pickNonEmpty($dxSec2['pdx'] ?? null, '-'),
            'dx_secondary_2_ptx' => $pickNonEmpty($dxSec2['ptx'] ?? null, '-'),
            'dx_secondary_2_pmx' => $pickNonEmpty($dxSec2['pmx'] ?? null, '-'),
            'dx_secondary_2_edu' => $pickNonEmpty($dxSec2['education'] ?? null, '-'),

            'dx_secondary_3_name' => $pickNonEmpty($dxSec3['name'] ?? null, $secondaryLines[2] ?? '-'),
            'dx_secondary_3_pdx' => $pickNonEmpty($dxSec3['pdx'] ?? null, '-'),
            'dx_secondary_3_ptx' => $pickNonEmpty($dxSec3['ptx'] ?? null, '-'),
            'dx_secondary_3_pmx' => $pickNonEmpty($dxSec3['pmx'] ?? null, '-'),
            'dx_secondary_3_edu' => $pickNonEmpty($dxSec3['education'] ?? null, '-'),

            'dx_complication_name' => $pickNonEmpty($dxComp['name'] ?? null, $compLines[0] ?? '-'),
            'dx_complication_pdx' => $pickNonEmpty($dxComp['pdx'] ?? null, '-'),
            'dx_complication_ptx' => $pickNonEmpty($dxComp['ptx'] ?? null, '-'),
            'dx_complication_pmx' => $pickNonEmpty($dxComp['pmx'] ?? null, '-'),
            'dx_complication_edu' => $pickNonEmpty($dxComp['education'] ?? null, '-'),
        ];

        return array_merge($basePlaceholders, $this->buildPediatricPlaceholders($soapRecord, $basePlaceholders));
    }

    /**
     * @return array{gender: string, age_years: int, age_months: int, age_days: int, age_label: string, dob_label: string, weight_kg: float|null, height_cm: float|null}
     */
    protected function resolvePediatricGrowthMeta(SoapRecord $soapRecord, array $ped): array
    {
        $patient = $soapRecord->patient;
        $examDate = $soapRecord->exam_date ?? now();
        $dob = $patient?->date_of_birth;

        $ageYears = is_numeric($ped['age_years'] ?? null) ? max(0, (int) $ped['age_years']) : null;
        $ageMonths = is_numeric($ped['age_months'] ?? null) ? max(0, (int) $ped['age_months']) : null;
        $ageDays = is_numeric($ped['age_days'] ?? null) ? max(0, (int) $ped['age_days']) : null;

        if ($ageYears === null && $ageMonths === null && $ageDays === null) {
            if ($dob !== null) {
                $diff = $dob->diff($examDate);
                $ageYears = (int) $diff->y;
                $ageMonths = (int) $diff->m;
                $ageDays = (int) $diff->d;
            } else {
                $ageYears = max(0, (int) ($patient?->computed_age ?? 0));
                $ageMonths = 0;
                $ageDays = 0;
            }
        }

        $ageYears ??= 0;
        $ageMonths ??= 0;
        $ageDays ??= 0;

        $parts = [];
        if ($ageYears > 0) {
            $parts[] = $ageYears.' tahun';
        }
        if ($ageMonths > 0 || $ageYears > 0) {
            $parts[] = $ageMonths.' bulan';
        }
        if ($ageDays > 0 || $parts === []) {
            $parts[] = $ageDays.' hari';
        }
        $ageLabel = implode(' ', $parts);

        $dobLabel = $dob ? $dob->locale('id')->translatedFormat('d F Y') : trim((string) ($ped['dob_text'] ?? ''));

        $parseFloat = static function (mixed $v): ?float {
            if ($v === null || $v === '') {
                return null;
            }
            $norm = str_replace(',', '.', trim((string) $v));

            return is_numeric($norm) ? (float) $norm : null;
        };

        return [
            'gender' => (string) ($patient?->gender ?? 'L'),
            'age_years' => $ageYears,
            'age_months' => $ageMonths,
            'age_days' => $ageDays,
            'age_label' => $ageLabel,
            'dob_label' => $dobLabel,
            'weight_kg' => $parseFloat($ped['weight_kg'] ?? null),
            'height_cm' => $parseFloat($ped['height_cm'] ?? null),
        ];
    }

    /**
     * @param  array<string, string>  $base
     * @return array<string, string>
     */
    protected function buildPediatricPlaceholders(SoapRecord $soapRecord, array $base): array
    {
        $detail = $soapRecord->detail;
        $mr = $detail?->morning_report_structured_json ?? [];
        $ped = is_array($mr['pediatric'] ?? null) ? $mr['pediatric'] : [];
        $orDash = fn (mixed $v): string => ($t = $this->flattenStructuredText($v)) !== '' ? $t : '-';

        $meta = $this->resolvePediatricGrowthMeta($soapRecord, $ped);
        $calc = $this->whoChartService->calculate(
            $meta['gender'],
            $meta['age_years'],
            $meta['age_months'],
            $meta['age_days'],
            $meta['weight_kg'],
            $meta['height_cm']
        );

        $ageDob = $meta['dob_label'] !== ''
            ? $meta['age_label'].' / '.$meta['dob_label']
            : $meta['age_label'];

        $isBlank = static fn (mixed $v): bool => $v === '' || $v === '-' || str_starts_with((string) $v, '[Belum terisi');
        $mrHpi = $this->flattenStructuredText($mr['hpi'] ?? null);
        $rawHpi = $this->flattenStructuredText($detail?->history_of_present_illness ?? null);
        $hpiMerged = ! $isBlank($mrHpi) ? $mrHpi : $rawHpi;
        if ($hpiMerged !== '') {
            $split = $this->splitPediatricHpi($hpiMerged);
            $hpi1Raw = $split['part1'];
            $hpi2Raw = $split['part2'];
        } else {
            $hpi1Raw = $this->flattenStructuredText($ped['hpi_part_1'] ?? null);
            $hpi2Raw = $this->flattenStructuredText($ped['hpi_part_2'] ?? null);
            if ($hpi1Raw !== '' && $hpi2Raw === '') {
                $split = $this->splitPediatricHpi($hpi1Raw);
                $hpi1Raw = $split['part1'];
                $hpi2Raw = $split['part2'];
            } elseif ($hpi1Raw === '' && $hpi2Raw === '') {
                $hpi1Raw = '-';
                $hpi2Raw = '-';
            }
        }

        $polished = is_array($mr['polished_histories'] ?? null) ? $mr['polished_histories'] : [];
        $pickPolished = static function (string $key, mixed $rawVal) use ($polished, $orDash): string {
            $p = trim((string) ($polished[$key] ?? ''));

            return $p !== '' ? $p : $orDash($rawVal);
        };

        $pmhRaw = $this->flattenStructuredText($polished['past_medical_history'] ?? ($detail?->past_medical_history ?? null));
        $allergyRaw = $this->flattenStructuredText($polished['allergy_history'] ?? ($detail?->allergy_history ?? null));
        $pmhAllergy = trim(implode("\n", array_filter([
            $pmhRaw,
            ($allergyRaw !== '' && ($pmhRaw === '' || ! str_contains(mb_strtolower($pmhRaw), mb_strtolower($allergyRaw)))) ? $allergyRaw : '',
        ])));

        $igdTtv = $this->flattenStructuredText($ped['igd_ttv_bullets'] ?? null);
        if ($igdTtv === '') {
            $hrRaw = filled($detail?->heart_rate)
                ? (string) $detail->heart_rate
                : $this->flattenStructuredText($ped['igd_hr_auscultation'] ?? null);
            $igdTtv = implode("\n", array_filter([
                filled($detail?->temperature) ? '●   Suhu : '.$detail->temperature.(str_contains(strtolower($detail->temperature), 'c') ? '' : ' °C (aksila)') : null,
                $hrRaw !== '' ? '●   HR : '.$hrRaw.(str_contains(strtolower($hrRaw), 'menit') ? '' : ' x/menit') : null,
                filled($detail?->respiratory_rate) ? '●   RR : '.$detail->respiratory_rate.(str_contains(strtolower($detail->respiratory_rate), 'menit') ? '' : ' x/menit') : null,
                filled($detail?->oxygen_saturation) ? '●   SpO2 : '.$detail->oxygen_saturation.(str_contains($detail->oxygen_saturation, '%') ? '' : ' %') : null,
                filled($detail?->blood_pressure) ? '●   TD : '.$detail->blood_pressure.(str_contains(strtolower($detail->blood_pressure), 'mmhg') ? '' : ' mmHg') : null,
            ])) ?: '-';
        } else {
            $igdTtv = $this->formatBulletLines($igdTtv, '●   ');
        }

        $wardTtv = $this->flattenStructuredText($ped['ward_ttv_bullets'] ?? null);
        if ($wardTtv === '') {
            $wardTtv = implode("\n", array_filter([
                filled($ped['ward_bp'] ?? null) ? '●   TD : '.$this->flattenStructuredText($ped['ward_bp']) : null,
                filled($ped['ward_temp'] ?? null) ? '●   Suhu : '.$this->flattenStructuredText($ped['ward_temp']) : null,
                filled($ped['ward_hr'] ?? null) ? '●   Nadi : '.$this->flattenStructuredText($ped['ward_hr']) : null,
                filled($ped['ward_rr'] ?? null) ? '●   RR : '.$this->flattenStructuredText($ped['ward_rr']) : null,
                filled($ped['ward_spo2'] ?? null) ? '●   SpO2 : '.$this->flattenStructuredText($ped['ward_spo2']) : null,
            ])) ?: '-';
        } else {
            $wardTtv = $this->formatBulletLines($wardTtv, '●   ');
        }

        $bbComma = $meta['weight_kg'] !== null ? str_replace('.', ',', rtrim(rtrim(number_format($meta['weight_kg'], 2, '.', ''), '0'), '.')) : '-';
        $pbClean = $meta['height_cm'] !== null ? str_replace('.', ',', rtrim(rtrim(number_format($meta['height_cm'], 1, '.', ''), '0'), '.')) : '-';
        $summaryBanner = sprintf(
            '%s / %s / %s / BB %s kg / PB %s cm',
            $base['patient_name'],
            $meta['age_label'],
            $calc['gender_label'],
            $bbComma,
            $pbClean
        );

        $dlImpRaw = $this->flattenStructuredText($ped['lab_blood_impression_numbered'] ?? ($mr['pediatric_lab_blood_numbered'] ?? null));
        if ($dlImpRaw === '') {
            $bloodLines = trim(implode("\n", array_filter([
                $this->flattenStructuredText($detail?->lab_blood ?? null),
                $this->flattenStructuredText($mr['lab_chemistry_summary'] ?? null),
            ])));
            if ($bloodLines !== '') {
                $dlImpRaw = app(OcrExtractionService::class)->formatNumberedLabLines($bloodLines);
            } else {
                $dlImpRaw = $this->flattenStructuredText($mr['lab_blood_impression'] ?? ($detail?->supporting_examination ?? null));
            }
        }

        $ulImp1 = $this->flattenStructuredText($ped['lab_urine_impression_1'] ?? ($mr['pediatric_lab_urine_1'] ?? null));
        $ulImp2 = $this->flattenStructuredText($ped['lab_urine_impression_2'] ?? ($mr['pediatric_lab_urine_2'] ?? null));
        if ($ulImp1 === '' && $ulImp2 === '') {
            $urineLines = $this->flattenStructuredText($detail?->lab_urine ?? null);
            if ($urineLines !== '') {
                $enrichedUrine = app(OcrExtractionService::class)->enrichNumberedLabExplanations('lab_urine', ['lab_urine' => $urineLines]);
                $ulImp1 = trim((string) ($enrichedUrine['lab_urine_impression_1'] ?? ''));
                $ulImp2 = trim((string) ($enrichedUrine['lab_urine_impression_2'] ?? ''));
            }
            if ($ulImp1 === '' && $ulImp2 === '') {
                $ulSplit = $this->splitTextIntoTwoHalves($this->flattenStructuredText($mr['lab_urine_impression'] ?? null));
                $ulImp1 = $ulSplit['part1'];
                $ulImp2 = $ulSplit['part2'];
            }
        }

        $hasPhysicalExamPhoto = $soapRecord->relationLoaded('attachments')
            ? $soapRecord->attachments->contains(fn ($a): bool => $a->attachment_type === 'physical_exam_image' && $a->include_in_ppt)
            : ($soapRecord->exists && $soapRecord->attachments()->where('attachment_type', 'physical_exam_image')->where('include_in_ppt', true)->exists());
        $patientPhysicalExamNote = $orDash($ped['patient_physical_exam_note'] ?? ($ped['ward_exam_genitalia_detail'] ?? ($ped['ward_exam_genitalia'] ?? null)));

        $plans = is_array($ped['plans'] ?? null) ? $ped['plans'] : [];
        $planVal = function (int $idx, string $key, string $fallback = '') use ($plans): string {
            $row = is_array($plans[$idx] ?? null) ? $plans[$idx] : [];
            $val = $this->flattenStructuredText($row[$key] ?? null);

            return $val !== '' ? $val : $fallback;
        };

        $problemList = $this->flattenStructuredText($ped['problem_list'] ?? ($detail?->temporary_problem_list ?? ($mr['temporary_problem_list'] ?? ($detail?->medical_problems ?? null))));

        return [
            'pediatric_case_title' => $orDash($ped['case_title'] ?? 'Kasus 1'),
            'pediatric_age_dob' => $ageDob,
            'mother_name' => $orDash($ped['mother_name'] ?? null),
            'mother_age' => $orDash($ped['mother_age'] ?? null),
            'mother_education' => $orDash($ped['mother_education'] ?? null),
            'mother_occupation' => $orDash($ped['mother_occupation'] ?? null),
            'father_name' => $orDash($ped['father_name'] ?? null),
            'father_age' => $orDash($ped['father_age'] ?? null),
            'father_education' => $orDash($ped['father_education'] ?? null),
            'father_occupation' => $orDash($ped['father_occupation'] ?? null),

            'hpi_pediatric_1' => $this->formatBulletLines($hpi1Raw, '●   '),
            'hpi_pediatric_2' => $this->formatBulletLines($hpi2Raw, '●   '),
            'pmh_allergy_pediatric' => $this->formatBulletLines($pmhAllergy, '●   '),
            'medications' => $this->formatBulletLines($pickPolished('medication_history', $detail?->medication_history), '●   '),
            'family_history' => $this->formatBulletLines($pickPolished('family_history', $detail?->family_history), '●   '),
            'hospitalization_surgery_history' => $this->formatBulletLines($pickPolished('hospitalization_history', $detail?->hospitalization_history), '●   '),
            'immunization_history' => $pickPolished('immunization_history', $ped['immunization_history'] ?? null),
            'prenatal_history' => $pickPolished('prenatal_history', $ped['prenatal_history'] ?? null),
            'natal_history' => $pickPolished('natal_history', $ped['natal_history'] ?? null),
            'neonatal_history' => $pickPolished('neonatal_history', $ped['neonatal_history'] ?? null),
            'feeding_asi' => $pickPolished('feeding_asi', $ped['feeding_asi'] ?? null),
            'feeding_sufor' => $pickPolished('feeding_sufor', $ped['feeding_sufor'] ?? null),
            'feeding_mpasi' => $pickPolished('feeding_mpasi', $ped['feeding_mpasi'] ?? null),
            'feeding_family' => $pickPolished('feeding_family', $ped['feeding_family'] ?? null),
            'dev_gross_motor' => $pickPolished('dev_gross_motor', $ped['dev_gross_motor'] ?? null),
            'dev_fine_motor' => $pickPolished('dev_fine_motor', $ped['dev_fine_motor'] ?? null),
            'dev_speech' => $pickPolished('dev_speech', $ped['dev_speech'] ?? null),
            'dev_social' => $pickPolished('dev_social', $ped['dev_social'] ?? null),
            'social_history' => $this->formatBulletLines($pickPolished('social_history', $detail?->social_history), '●   '),

            'igd_ttv_bullets' => $igdTtv,
            'ward_name' => $orDash($ped['ward_name'] ?? ($soapRecord->department ?: 'SERUNI')),
            'ward_general_condition' => $orDash($ped['ward_general_condition'] ?? $detail?->general_condition),
            'ward_gcs' => $orDash($ped['ward_gcs'] ?? $detail?->gcs),
            'ward_illness_severity' => $orDash($ped['ward_illness_severity'] ?? null),
            'ward_ttv_bullets' => $wardTtv,
            'weight_kg' => $bbComma,
            'height_cm' => $pbClean,
            'head_circumference_cm' => $orDash($ped['head_circumference_cm'] ?? null),
            'muac_cm' => $orDash($ped['muac_cm'] ?? null),
            'ward_exam_head_neck' => $this->formatBulletLines($orDash($ped['ward_exam_head_neck'] ?? $detail?->exam_head_neck), '●   '),
            'ward_exam_thorax' => $this->formatSlide5PhysicalExam('thorax', $orDash($ped['ward_exam_thorax'] ?? $detail?->exam_thorax)),
            'ward_exam_abdomen' => $this->formatBulletLines($orDash($ped['ward_exam_abdomen'] ?? $detail?->exam_abdomen), '●   '),
            'ward_exam_extremities' => $this->formatBulletLines($orDash($ped['ward_exam_extremities'] ?? $detail?->exam_extremities), '●   '),
            'ward_exam_genitalia' => $this->formatBulletLines($orDash($ped['ward_exam_genitalia'] ?? null), '●   '),
            'ward_exam_genitalia_detail' => $patientPhysicalExamNote,
            'patient_physical_exam_note' => $patientPhysicalExamNote,
            'physical_exam_image_note' => $hasPhysicalExamPhoto ? 'Foto Pemeriksaan Fisik Pasien' : 'Foto pemeriksaan fisik pasien belum diunggah.',

            'pediatric_summary_banner' => $summaryBanner,
            'bb_u_range' => (string) ($ped['bb_u_range_override'] ?? $calc['bb_u']['range']),
            'bb_u_status' => (string) ($ped['bb_u_status_override'] ?? $calc['bb_u']['status']),
            'pb_u_label' => (string) $calc['pb_u']['indicator'],
            'pb_u_range' => (string) ($ped['pb_u_range_override'] ?? $calc['pb_u']['range']),
            'pb_u_status' => (string) ($ped['pb_u_status_override'] ?? $calc['pb_u']['status']),
            'bb_pb_label' => (string) $calc['bb_pb']['indicator'],
            'bb_pb_range' => (string) ($ped['bb_pb_range_override'] ?? $calc['bb_pb']['range']),
            'bb_pb_status' => (string) ($ped['bb_pb_status_override'] ?? $calc['bb_pb']['status']),

            'lab_blood_impression_numbered' => $dlImpRaw !== '' ? $dlImpRaw : '-',
            'lab_urine_impression_1' => $ulImp1 !== '' ? $ulImp1 : '-',
            'lab_urine_impression_2' => $ulImp2 !== '' ? $ulImp2 : '-',
            'urine_collection_method' => $orDash($ped['urine_collection_method'] ?? 'Diambil melalui kateter urin'),
            'pediatric_problem_list' => $this->formatBulletLines($problemList, '●   '),

            'plan_1_no' => $planVal(0, 'no', '1'),
            'plan_1_problem' => $planVal(0, 'problem', $base['dx_complication_name'] !== '-' ? $base['dx_complication_name'] : $base['dx_primary_name']),
            'plan_1_diagnostic' => $planVal(0, 'diagnostic', ''),
            'plan_1_therapy' => $planVal(0, 'therapy', $base['dx_primary_ptx']),
            'plan_1_monitoring' => $planVal(0, 'monitoring', $base['dx_primary_pmx']),
            'plan_1_education' => $planVal(0, 'education', $base['dx_primary_edu']),

            'plan_2_no' => $planVal(1, 'no', '2'),
            'plan_2_problem' => $planVal(1, 'problem', $base['dx_primary_name']),
            'plan_2_diagnostic' => $planVal(1, 'diagnostic', $base['dx_primary_pdx']),
            'plan_2_therapy' => $planVal(1, 'therapy', $base['dx_primary_ptx']),
            'plan_2_monitoring' => $planVal(1, 'monitoring', $base['dx_primary_pmx']),
            'plan_2_education' => $planVal(1, 'education', $base['dx_primary_edu']),

            'plan_3_no' => $planVal(2, 'no', '3'),
            'plan_3_problem' => $planVal(2, 'problem', $base['dx_secondary_1_name']),
            'plan_3_diagnostic' => $planVal(2, 'diagnostic', $base['dx_secondary_1_pdx']),
            'plan_3_therapy' => $planVal(2, 'therapy', $base['dx_secondary_1_ptx']),
            'plan_3_monitoring' => $planVal(2, 'monitoring', $base['dx_secondary_1_pmx']),
            'plan_3_education' => $planVal(2, 'education', $base['dx_secondary_1_edu']),

            'plan_4_no' => $planVal(3, 'no', ''),
            'plan_4_problem' => $planVal(3, 'problem', ''),
            'plan_4_diagnostic' => $planVal(3, 'diagnostic', ''),
            'plan_4_therapy' => $planVal(3, 'therapy', ''),
            'plan_4_monitoring' => $planVal(3, 'monitoring', ''),
            'plan_4_education' => $planVal(3, 'education', ''),
        ];
    }

    /**
     * Split merged pediatric RPS text across Slide 2 and Slide 3 when long so font size stays readable.
     *
     * @return array{part1: string, part2: string}
     */
    protected function splitPediatricHpi(string $hpi): array
    {
        $clean = trim($hpi);
        if ($clean === '' || $clean === '-') {
            return ['part1' => '-', 'part2' => '-'];
        }

        $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $clean) ?: [])));
        if (count($lines) === 1 && mb_strlen($clean) > 650) {
            $sentences = array_values(array_filter(array_map('trim', preg_split('/(?<=[.!?])\s+/u', $clean) ?: [])));
            if (count($sentences) > 1) {
                $lines = $sentences;
            }
        }
        if (count($lines) <= 1) {
            return ['part1' => implode("\n", $lines), 'part2' => '-'];
        }

        $lineWeights = array_map(
            static fn (string $line): int => max(1, (int) ceil(mb_strlen($line) / 105)),
            $lines
        );
        $totalWeight = array_sum($lineWeights);

        if (count($lines) <= 4 && $totalWeight <= 10) {
            return ['part1' => implode("\n", $lines), 'part2' => '-'];
        }

        if ($totalWeight <= 12 && count($lines) <= 6) {
            return ['part1' => implode("\n", $lines), 'part2' => '-'];
        }

        $targetWeight = (int) ceil($totalWeight / 2);
        $acc = 0;
        $splitIndex = 1;
        foreach ($lineWeights as $idx => $weight) {
            $acc += $weight;
            $splitIndex = $idx + 1;
            if ($acc >= $targetWeight) {
                break;
            }
        }
        $splitIndex = max(1, min(count($lines) - 1, $splitIndex));

        return [
            'part1' => implode("\n", array_slice($lines, 0, $splitIndex)),
            'part2' => implode("\n", array_slice($lines, $splitIndex)),
        ];
    }

    /**
     * @return array{part1: string, part2: string}
     */
    protected function splitTextIntoTwoHalves(string $text): array
    {
        $clean = trim($text);
        if ($clean === '' || $clean === '-') {
            return ['part1' => '-', 'part2' => '-'];
        }

        $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $clean) ?: [])));
        if (count($lines) <= 8) {
            return ['part1' => implode("\n", $lines), 'part2' => '-'];
        }

        $half = (int) ceil(count($lines) / 2);

        return [
            'part1' => implode("\n", array_slice($lines, 0, $half)),
            'part2' => implode("\n", array_slice($lines, $half)),
        ];
    }

    protected function flattenStructuredText(mixed $val): string
    {
        if ($val === null || is_bool($val)) {
            return '';
        }

        if (is_scalar($val)) {
            return trim((string) $val);
        }

        if (! is_array($val) || $val === []) {
            return '';
        }

        return implode("\n", $this->flattenStructuredLines($val));
    }

    /**
     * Flatten nested AI/structured arrays (string lists, titled objects, or associative maps) into clean lines.
     *
     * @return list<string>
     */
    protected function flattenStructuredLines(array $items): array
    {
        $lines = [];
        $headingKeys = ['title', 'name', 'problem', 'diagnosis', 'header', 'heading', 'label', 'kategori', 'masalah'];
        $wrapperKeys = ['text', 'value', 'content', 'summary', 'description'];

        if (! array_is_list($items)) {
            $heading = '';
            $consumedKey = null;
            foreach ($headingKeys as $hKey) {
                if (isset($items[$hKey]) && is_scalar($items[$hKey]) && ! is_bool($items[$hKey])) {
                    $candidate = trim((string) $items[$hKey]);
                    if ($candidate !== '') {
                        $heading = $candidate;
                        $consumedKey = $hKey;
                        break;
                    }
                }
            }

            if ($heading !== '') {
                $lines[] = $heading;
                foreach ($items as $subKey => $subVal) {
                    if ($subKey === $consumedKey) {
                        continue;
                    }
                    $subLines = $subVal === null || is_bool($subVal)
                        ? []
                        : (is_array($subVal) ? $this->flattenStructuredLines($subVal) : array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) $subVal) ?: [])));
                    foreach ($subLines as $subLine) {
                        $lines[] = preg_match('/^([-•*]|\d+\.)\s/', $subLine) ? $subLine : '- '.$subLine;
                    }
                }

                return $lines;
            }

            foreach ($items as $key => $subVal) {
                $subLines = $subVal === null || is_bool($subVal)
                    ? []
                    : (is_array($subVal) ? $this->flattenStructuredLines($subVal) : array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) $subVal) ?: [])));
                if ($subLines === []) {
                    continue;
                }

                $keyStr = trim((string) $key);
                if (is_string($key) && $keyStr !== '' && ! ctype_digit($keyStr) && ! in_array(strtolower($keyStr), $wrapperKeys, true)) {
                    if (is_array($subVal)) {
                        $lines[] = $keyStr;
                        foreach ($subLines as $subLine) {
                            $lines[] = preg_match('/^([-•*]|\d+\.)\s/', $subLine) ? $subLine : '- '.$subLine;
                        }
                    } else {
                        $lines[] = $keyStr.': '.implode(' ', $subLines);
                    }
                } else {
                    foreach ($subLines as $subLine) {
                        $lines[] = $subLine;
                    }
                }
            }

            return $lines;
        }

        foreach ($items as $item) {
            if ($item === null || is_bool($item)) {
                continue;
            }
            if (is_array($item)) {
                foreach ($this->flattenStructuredLines($item) as $nestedLine) {
                    if ($nestedLine !== '') {
                        $lines[] = $nestedLine;
                    }
                }
            } else {
                $text = trim((string) $item);
                if ($text !== '') {
                    $lines[] = $text;
                }
            }
        }

        return $lines;
    }

    /**
     * Format Slide 2 RPS text into "- " bullets and split cleanly across Slide 10 & Slide 11 if long.
     *
     * @return array{part1: string, part2: string}
     */
    protected function formatRpsBulletsForProblemTables(string $hpi): array
    {
        $clean = trim($hpi);
        if ($clean === '' || $clean === '-') {
            return ['part1' => '-', 'part2' => ''];
        }

        $rawLines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $clean) ?: [])));
        $items = [];
        foreach ($rawLines as $line) {
            $stripped = ltrim($line, "-•●* \t");
            if ($stripped === '') {
                continue;
            }
            if (count($rawLines) <= 2 && mb_strlen($stripped) > 160) {
                $sentences = array_values(array_filter(array_map('trim', preg_split('/(?<=[.!?])\s+/', $stripped) ?: [])));
                foreach ($sentences as $sentence) {
                    if ($sentence !== '') {
                        $items[] = $sentence;
                    }
                }
            } else {
                $items[] = $stripped;
            }
        }

        if ($items === []) {
            return ['part1' => '-', 'part2' => ''];
        }

        $part1 = [];
        $part2 = [];
        $chars = 0;
        foreach ($items as $item) {
            $bullet = '- '.$item;
            if (count($part1) < 5 && ($chars + mb_strlen($bullet) <= 620 || $part1 === [])) {
                $part1[] = $bullet;
                $chars += mb_strlen($bullet);
            } else {
                $part2[] = $bullet;
            }
        }

        return [
            'part1' => implode("\n", $part1),
            'part2' => implode("\n", $part2),
        ];
    }

    /**
     * Extract only abnormal/positive physical exam findings for Slide 10 Objektif.
     */
    protected function extractAbnormalPhysicalFindings(string $region, string $text): string
    {
        $clean = trim($text);
        if ($clean === '' || $clean === '-') {
            return '';
        }

        $findings = [];
        $seen = [];
        $push = static function (string $item) use (&$findings, &$seen): void {
            $trimmed = trim($item, " \t\n\r\0\x0B.,;");
            if ($trimmed === '') {
                return;
            }
            $key = mb_strtolower($trimmed);
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $findings[] = $trimmed;
            }
        };

        $working = $clean;
        if ($region === 'head_neck') {
            if (preg_match('/(?:A\/I\/C\/D|Anemis\/Icterus\/Cyanosis\/Dyspne[au])\s*:\s*([+\-])\s*\/\s*([+\-])\s*\/\s*([+\-])\s*\/\s*([+\-])/i', $working, $m)) {
                $labels = ['Anemis', 'Ikterus', 'Sianosis', 'Dyspnea'];
                foreach ([1, 2, 3, 4] as $idx) {
                    if ($m[$idx] === '+') {
                        $push($labels[$idx - 1].' (+)');
                    }
                }
                $working = str_replace($m[0], '', $working);
            }
        }

        $clauses = preg_split('/[.;\n]+|,/', $working) ?: [];
        $normalPatterns = [
            '/\(-\s*\/?\s*-?\)\s*$/u',
            '/\(\s*-\s*\)\s*$/u',
            '/-\s*\/\s*-\s*$/u',
            '/:\s*-\s*$/u',
            '/tidak\s+(?:teraba|nampak|tampak|ada|ditemukan|didapatkan)/i',
            '/dalam\s+batas\s+normal/i',
            '/^(?:normal|simetris(?:\s*\(\+\))?|soepl|supel|timpani|tympani)$/i',
            '/^S1\s*\/?\s*S2\s+tunggal(?:\s+reguler)?$/i',
            '/^Vesikuler\s*(?:\(?\s*\+\s*\/\s*\+\s*\)?)?$/i',
            '/^Sonor\s*(?:\/\s*Sonor|\(?\s*\+\s*\/\s*\+\s*\)?)?$/i',
            '/^(?:fremitus\s+(?:raba|suara)(?:\s+(?:dan|&)\s+(?:raba|suara))?\s+sama(?:\s+D\s*\/\s*S)?|batas\s+jantung\s+normal)$/i',
            '/^(?:gerak\s+(?:dinding\s+)?dada\s+simetris|gerak\s+nafas\s+dada\s+sama|bising\s+usus\s*\(\+\)\s*normal|turgor\s+kulit\s+normal|crt\s*<\s*2\s*(?:detik|dtk|s))$/i',
            '/^(?:akral\s+hangat\s+kering\s+merah|akral\s+hkm)$/i',
        ];

        foreach ($clauses as $clause) {
            $piece = ltrim(trim($clause), "-•●○* \t");
            if ($piece === '') {
                continue;
            }
            // Strip section/sub-region labels like "Cor:", "Pulmo:", "Cor - I:", "Pulmo - P:", "I:", "P:", "A:", "Ekstremitas atas:"
            $piece = preg_replace('/^(?:(?:Cor|Pulmo|Kepala\s*\/\s*Leher|Abdomen|Ekstremitas(?:\s+(?:atas|bawah)(?:\s*(?:dan|&)\s*bawah)?)?)\s*(?:[:\-]\s*)+)+/i', '', $piece) ?? $piece;
            $piece = preg_replace('/^(?:(?:P\/P|[IPA])\s*:\s*)+/i', '', trim($piece)) ?? $piece;
            $piece = trim($piece);
            if ($piece === '') {
                continue;
            }

            $isNormal = false;
            foreach ($normalPatterns as $pattern) {
                if (preg_match($pattern, $piece)) {
                    $isNormal = true;
                    break;
                }
            }
            if ($isNormal) {
                continue;
            }

            // Skip bare negative flags like "Anemis (-)"
            if (preg_match('/\(-\)\s*$/', $piece)) {
                continue;
            }

            $push($piece);
        }

        return implode(', ', $findings);
    }

    /**
     * Split multi-sentence Lab Blood impression cleanly across Slide 10 & Slide 11 Objektif.
     *
     * @return array{slide10: string, slide11: string}
     */
    protected function splitLabBloodImpression(string $impression): array
    {
        $clean = trim($impression);
        if ($clean === '' || $clean === '-') {
            return ['slide10' => '', 'slide11' => ''];
        }

        $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $clean) ?: [])));
        $sentences = [];
        foreach ($lines as $line) {
            $stripped = ltrim($line, "-•●* \t");
            $parts = array_values(array_filter(array_map('trim', preg_split('/(?<=[.!?])\s+/', $stripped) ?: [])));
            foreach ($parts as $part) {
                if ($part !== '') {
                    $sentences[] = $part;
                }
            }
        }

        if ($sentences === []) {
            return ['slide10' => $clean, 'slide11' => ''];
        }

        if (count($sentences) === 1) {
            return ['slide10' => $sentences[0], 'slide11' => ''];
        }

        $splitIndex = (int) ceil(count($sentences) / 2);
        $firstHalf = array_slice($sentences, 0, $splitIndex);
        $secondHalf = array_slice($sentences, $splitIndex);

        $slide10 = implode(' ', $firstHalf);
        $slide11 = implode("\n", array_map(static fn (string $sentence): string => '- '.$sentence, $secondHalf));

        return [
            'slide10' => $slide10,
            'slide11' => $slide11,
        ];
    }

    /**
     * Split very long Temporary/Permanent Problem List across Slide 10 and Slide 11.
     *
     * @return array{part1: string, part2: string}
     */
    protected function splitProblemListAcrossSlides(string $text, int $maxLines = 14, int $maxChars = 750): array
    {
        $clean = trim($text);
        if ($clean === '' || $clean === '-') {
            return ['part1' => '', 'part2' => ''];
        }

        $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $clean) ?: [])));
        if (count($lines) <= $maxLines && mb_strlen($clean) <= $maxChars) {
            return ['part1' => $clean, 'part2' => ''];
        }

        // Group heading lines with their subsequent sub-bullet lines so Permanent Problem headings stay with points.
        $blocks = [];
        foreach ($lines as $line) {
            $isSubBullet = (bool) preg_match('/^[-•●*]\s+/', $line);
            if ($isSubBullet && $blocks !== []) {
                $blocks[count($blocks) - 1][] = $line;
            } else {
                $blocks[] = [$line];
            }
        }

        $part1 = [];
        $part2 = [];
        $chars = 0;
        foreach ($blocks as $block) {
            $blockText = implode("\n", $block);
            $blockLines = count($block);
            $blockLen = mb_strlen($blockText);
            if ($part2 === [] && count($part1) + $blockLines <= $maxLines && ($chars + $blockLen <= $maxChars || $part1 === [])) {
                foreach ($block as $bLine) {
                    $part1[] = $bLine;
                }
                $chars += $blockLen + 1;
            } else {
                foreach ($block as $bLine) {
                    $part2[] = $bLine;
                }
            }
        }

        return [
            'part1' => implode("\n", $part1),
            'part2' => implode("\n", $part2),
        ];
    }

    /**
     * Format multi-line or comma-delimited text into clean bulleted lines for Slides 2 & 3.
     */
    protected function formatBulletLines(string $text, string $bullet = '•   '): string
    {
        $clean = trim($text);
        if ($clean === '' || $clean === '-') {
            return '-';
        }

        $rawLines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $clean) ?: [])));
        $items = [];
        foreach ($rawLines as $line) {
            $stripped = ltrim($line, "-•●* \t");
            if ($stripped !== '') {
                $items[] = $bullet.$stripped;
            }
        }

        return $items !== [] ? implode("\n", $items) : $clean;
    }

    /**
     * Format regional physical exam text into hierarchical bullet lines for Slide 5.
     */
    protected function formatSlide5PhysicalExam(string $region, string $text): string
    {
        $clean = trim($text);
        if ($clean === '' || $clean === '-') {
            return '-';
        }

        // Normalize existing bullet markers so both prose and semi-bulleted DB records render consistently.
        $clean = preg_replace('/^[ \t]*[•○●*][ \t]*/mu', '', $clean) ?? $clean;
        $clean = trim($clean);
        if ($clean === '' || $clean === '-') {
            return '-';
        }

        if ($region === 'head_neck') {
            return $this->formatSlide5HeadNeck($clean);
        }

        if ($region === 'thorax') {
            return $this->formatSlide5Thorax($clean);
        }

        if ($region === 'abdomen') {
            return $this->formatSlide5Abdomen($clean);
        }

        if ($region === 'extremities') {
            return $this->formatSlide5Extremities($clean);
        }

        return $this->formatBulletLines($clean, '•   ');
    }

    protected function formatSlide5HeadNeck(string $clean): string
    {
        $lines = [];
        $working = $clean;

        if (preg_match('/(?:A\/I\/C\/D|Anemis\/Icterus\/Cyanosis\/Dyspne[au])\s*:\s*([^\n.,;]+)/i', $working, $m)) {
            $lines[] = '•   A/I/C/D : '.trim($m[1]);
            $working = str_replace($m[0], '', $working);
        } else {
            $flags = ['a' => null, 'i' => null, 'c' => null, 'd' => null];
            $flagPatterns = [
                'a' => '/(?:konjungtiva\s+)?anemis?\s*\(\s*([+\-])\s*\)/i',
                'i' => '/(?:sklera\s+)?(?:ikterik|ikterus|icterus)\s*\(\s*([+\-])\s*\)/i',
                'c' => '/(?:sianosis|cyanosis)\s*\(\s*([+\-])\s*\)/i',
                'd' => '/(?:dispnea|dyspnea|dyspneu)\s*\(\s*([+\-])\s*\)/i',
            ];
            foreach ($flagPatterns as $key => $pattern) {
                if (preg_match($pattern, $working, $fm)) {
                    $flags[$key] = $fm[1];
                    $working = str_replace($fm[0], '', $working);
                }
            }
            if (in_array('+', $flags, true) || in_array('-', $flags, true)) {
                $lines[] = sprintf(
                    '•   A/I/C/D : %s/%s/%s/%s',
                    $flags['a'] ?? '-',
                    $flags['i'] ?? '-',
                    $flags['c'] ?? '-',
                    $flags['d'] ?? '-'
                );
            }
        }

        $parts = array_values(array_filter(array_map(
            'trim',
            preg_split('/[.\n;]+|(?<=\))\s*,\s*|,(?=\s*(?:Pembesaran|Deviasi|Faring|Mukosa|Peningkatan|JVP|KGB))/iu', $working) ?: []
        )));

        foreach ($parts as $part) {
            $stripped = trim(ltrim($part, "-•●* \t"), " \t,");
            if ($stripped === '') {
                continue;
            }
            if (preg_match('/^Pembesaran\s+kelenjar\s+tiroid(?:\s+D\s*\/\s*S)?\s*(?::\s*([+\-](?:\s*\/\s*[+\-])?)|\(\s*([+\-](?:\s*\/\s*[+\-])?)\s*\))$/iu', $stripped, $tm)) {
                $val = trim((string) (($tm[1] ?? '') !== '' ? $tm[1] : ($tm[2] ?? '-')));
                if ($val === '-' || $val === '+') {
                    $val = $val.'/'.$val;
                }
                $lines[] = '•   Pembesaran kelenjar tiroid D/S: '.str_replace(' ', '', $val);
            } elseif (preg_match('/^Deviasi\s+trakea\s*(?::\s*([+\-])|\(\s*([+\-])\s*\))$/iu', $stripped, $dm)) {
                $val = trim((string) (($dm[1] ?? '') !== '' ? $dm[1] : ($dm[2] ?? '-')));
                $lines[] = '•   Deviasi trakea : '.$val;
            } else {
                $lines[] = '•   '.$stripped;
            }
        }

        return $lines !== [] ? implode("\n", $lines) : '•   '.$clean;
    }

    protected function formatSlide5Thorax(string $clean): string
    {
        $corItems = [];
        $pulmoItems = [];

        $rawLines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $clean) ?: [])));
        $hasChecklistPrefix = false;
        foreach ($rawLines as $line) {
            if (preg_match('/^(Cor|Pulmo)\s*-\s*(.+)$/iu', $line)) {
                $hasChecklistPrefix = true;
                break;
            }
        }

        if ($hasChecklistPrefix) {
            foreach ($rawLines as $line) {
                $stripped = ltrim($line, "-•●○* \t");
                if (preg_match('/^Cor\s*[:\-]\s*(.+)$/iu', $stripped, $m)) {
                    $corItems[] = trim($m[1]);
                } elseif (preg_match('/^Pulmo\s*[:\-]\s*(.+)$/iu', $stripped, $m)) {
                    $pulmoItems[] = trim($m[1]);
                }
            }
        } else {
            $sections = preg_split('/\b(Cor|Pulmo)\s*:\s*/i', $clean, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
            if (is_array($sections) && count($sections) >= 2) {
                for ($idx = 0; $idx < count($sections); $idx++) {
                    $token = trim($sections[$idx]);
                    if (preg_match('/^(Cor|Pulmo)$/i', $token) && isset($sections[$idx + 1])) {
                        $body = trim($sections[$idx + 1], " \t\n\r\0\x0B.");
                        $items = array_values(array_filter(array_map('trim', preg_split('/;\s*|\n+/', $body) ?: [])));
                        if (strtolower($token) === 'cor') {
                            $corItems = array_merge($corItems, $items);
                        } else {
                            $pulmoItems = array_merge($pulmoItems, $items);
                        }
                        $idx++;
                    }
                }
            }
        }

        if ($corItems === [] && $pulmoItems === []) {
            return $this->formatBulletLines($clean, '•   ');
        }

        $lines = [];
        if ($corItems !== []) {
            $lines[] = '•   Cor';
            foreach ($this->normalizeThoraxSectionItems('cor', $corItems) as $sub) {
                $lines[] = '    ○   '.$sub;
            }
        }
        if ($pulmoItems !== []) {
            $lines[] = '•   Pulmo';
            foreach ($this->normalizeThoraxSectionItems('pulmo', $pulmoItems) as $sub) {
                $lines[] = '    ○   '.$sub;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Normalize Cor or Pulmo findings into I, P, P, A lines.
     *
     * @param  list<string>  $items
     * @return list<string>
     */
    protected function normalizeThoraxSectionItems(string $section, array $items): array
    {
        $cleanItems = array_values(array_filter(array_map(
            static fn (string $s): string => ltrim(trim($s), "-•●○* \t"),
            $items
        )));

        $explicitCount = 0;
        foreach ($cleanItems as $item) {
            if (preg_match('/^[IPA]\s*:/i', $item)) {
                $explicitCount++;
            }
        }

        if ($explicitCount > 0 && $explicitCount === count($cleanItems)) {
            return array_map(
                static fn (string $item): string => preg_replace('/^([IPA])\s*:\s*/i', '$1 : ', $item) ?? $item,
                $cleanItems
            );
        }

        $buckets = ['I' => [], 'P1' => [], 'P2' => [], 'A' => [], 'extra' => []];
        $clauses = [];
        foreach ($cleanItems as $item) {
            if (preg_match('/^([IPA])\s*:\s*(.+)$/i', $item, $m)) {
                $letter = strtoupper($m[1]);
                if ($letter === 'I') {
                    $buckets['I'][] = trim($m[2]);
                } elseif ($letter === 'A') {
                    $buckets['A'][] = trim($m[2]);
                } elseif ($buckets['P1'] === []) {
                    $buckets['P1'][] = trim($m[2]);
                } else {
                    $buckets['P2'][] = trim($m[2]);
                }

                continue;
            }

            foreach (preg_split('/\s*,\s*/', $item) ?: [] as $part) {
                $trimmed = trim($part);
                if ($trimmed !== '') {
                    $clauses[] = $trimmed;
                }
            }
        }

        foreach ($clauses as $clause) {
            $lower = mb_strtolower($clause);
            if ($section === 'cor') {
                if (preg_match('/ictus\s+cordis\s+(tidak\s+)?(tampak|nampak)\s+dan\s+(tidak\s+)?teraba/i', $clause, $im)) {
                    $verbI = strtolower($im[2]);
                    $negI = ! empty($im[1]) ? "tidak {$verbI}" : $verbI;
                    $negP = ! empty($im[3]) ? 'tidak teraba' : 'teraba';
                    $buckets['I'][] = "Ictus cordis {$negI}";
                    $buckets['P1'][] = "Ictus cordis {$negP}";
                } elseif (preg_match('/(?:dinding\s+dada|tampak|nampak|terlihat|voussure)/i', $lower)) {
                    $buckets['I'][] = $clause;
                } elseif (preg_match('/(?:teraba|thrill|heave|kuat\s+angkat)/i', $lower)) {
                    $buckets['P1'][] = $clause;
                } elseif (preg_match('/(?:batas\s+jantung)/i', $lower)) {
                    $buckets['P2'][] = $clause;
                } elseif (preg_match('/(?:s1|s2|tunggal|reguler|murmur|gallop|bunyi\s+jantung|bising\s+jantung)/i', $lower)) {
                    $buckets['A'][] = $clause;
                } else {
                    $buckets['extra'][] = $clause;
                }
            } else {
                if (preg_match('/(?:gerak\s+(?:dinding\s+)?dada|dinding\s+dada|retraksi|pengembangan)/i', $lower)) {
                    $buckets['I'][] = $clause;
                } elseif (preg_match('/(?:fremitus|gerak\s+naf?as|krepitasi)/i', $lower)) {
                    $buckets['P1'][] = $clause;
                } elseif (preg_match('/(?:sonor|hipersonor|redup|pekak|timpani)/i', $lower)) {
                    $buckets['P2'][] = $clause;
                } elseif (preg_match('/(?:vesikuler|vesikular|rh?onk?h?i|rh?onch?i|wheezing|suara\s+naf?as|bronkovesikuler|stridor)/i', $lower)) {
                    $buckets['A'][] = $clause;
                } else {
                    $buckets['extra'][] = $clause;
                }
            }
        }

        $result = [];
        foreach (['I' => 'I', 'P1' => 'P', 'P2' => 'P', 'A' => 'A'] as $key => $label) {
            if ($buckets[$key] !== []) {
                $result[] = $label.' : '.implode(', ', $buckets[$key]);
            }
        }
        foreach ($buckets['extra'] as $extra) {
            $result[] = $extra;
        }

        return $result !== [] ? $result : $cleanItems;
    }

    protected function formatSlide5Abdomen(string $clean): string
    {
        $rawParts = array_values(array_filter(array_map(
            static fn (string $s): string => ltrim(trim($s), "-•●○* \t"),
            preg_split('/;\s*|\n+/', $clean) ?: []
        )));

        $explicitCount = 0;
        $hasCombinedPP = false;
        foreach ($rawParts as $part) {
            if (preg_match('/^P\/P\s*:/i', $part)) {
                $hasCombinedPP = true;
            } elseif (preg_match('/^[IAP]\s*:/i', $part)) {
                $explicitCount++;
            }
        }

        if (! $hasCombinedPP && $explicitCount > 0 && $explicitCount >= count($rawParts) - 1) {
            return implode("\n", array_map(
                static fn (string $p): string => '•   '.(preg_replace('/^([IAP])\s*:\s*/i', '$1 : ', $p) ?? $p),
                $rawParts
            ));
        }

        $buckets = ['I' => [], 'A' => [], 'P1' => [], 'P2' => [], 'extra' => []];
        $clauses = [];
        foreach ($rawParts as $part) {
            if (preg_match('/^([IA])\s*:\s*(.+)$/i', $part, $m)) {
                $buckets[strtoupper($m[1])][] = trim($m[2]);

                continue;
            }
            $body = preg_replace('/^(?:P\/P|[IPA])\s*:\s*/i', '', $part) ?? $part;
            foreach (preg_split('/\s*,\s*/', $body) ?: [] as $sub) {
                $trimmed = trim($sub);
                if ($trimmed !== '') {
                    $clauses[] = $trimmed;
                }
            }
        }

        foreach ($clauses as $clause) {
            $lower = mb_strtolower($clause);
            if (preg_match('/(?:distend|distensi|simetris|scar|sikatriks|striae|cembung|datar)/i', $lower)) {
                $buckets['I'][] = $clause;
            } elseif (preg_match('/(?:bising\s+usus|peristaltik|metallic|bruit)/i', $lower)) {
                $buckets['A'][] = $clause;
            } elseif (preg_match('/(?:timpani|tympani|undulasi|shifting\s+dullness|pekak)/i', $lower)) {
                $buckets['P1'][] = $clause;
            } elseif (preg_match('/(?:redup|supel|soepl|massa|hepatomegal|splenomegal|hepatosplenomegal|hepar|lien|nyeri\s+tekan|defans)/i', $lower)) {
                $buckets['P2'][] = $clause;
            } else {
                $buckets['extra'][] = $clause;
            }
        }

        $lines = [];
        foreach (['I' => 'I', 'A' => 'A', 'P1' => 'P', 'P2' => 'P'] as $key => $label) {
            if ($buckets[$key] !== []) {
                $lines[] = '•   '.$label.' : '.implode(', ', $buckets[$key]);
            }
        }
        foreach ($buckets['extra'] as $extra) {
            $lines[] = '•   '.$extra;
        }

        return $lines !== [] ? implode("\n", $lines) : $this->formatBulletLines($clean, '•   ');
    }

    protected function formatSlide5Extremities(string $clean): string
    {
        $parts = array_values(array_filter(array_map(
            static fn (string $p): string => rtrim(ltrim(trim($p), "-•●○* \t"), '.'),
            preg_split('/\n+|;\s*|(?<=normal)\.\s+|(?<=paha)\.\s+|\.\s+(?=Ekstremitas)/i', $clean) ?: []
        )));

        $lines = [];
        foreach ($parts as $part) {
            if (preg_match('/^Ekstremitas\s+atas\s+(?:dan|&)\s+bawah\s*(?::\s*|\s+)(.+)$/iu', $part, $m)) {
                $detail = ucfirst(trim($m[1]));
                $lines[] = '•   Ekstremitas atas: '.$detail;
                $lines[] = '•   Ekstremitas bawah: '.$detail;
            } elseif ($part !== '') {
                $lines[] = '•   '.$part;
            }
        }

        return $lines !== [] ? implode("\n", $lines) : '•   '.$clean;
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

            if (
                preg_match('/\{\{\s*lab_blood_impression\s*\}\}/', $text)
                && $xpath->query('./a:pPr/a:buChar', $paragraph)->length > 0
                && ! str_contains((string) $replaced, "\n")
            ) {
                $impSplit = $this->splitLabBloodImpression((string) $replaced);
                if ($impSplit['slide10'] !== '' && $impSplit['slide11'] !== '') {
                    $impPart2 = ltrim(preg_replace('/\r?\n-\s+/', "\n", $impSplit['slide11']) ?? $impSplit['slide11'], "- \t");
                    $replaced = $impSplit['slide10']."\n".$impPart2;
                }
            }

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
            $inTable = $parentTxBody->parentNode instanceof DOMElement && $parentTxBody->parentNode->localName === 'tc';

            if ($parentTxBody instanceof DOMElement && $parentTxBody->namespaceURI === self::NS_P) {
                $this->ensureBodyAutofit($dom, $xpath, $parentTxBody);
            }

            $lineCount = count($lines);
            foreach ($lines as $idx => $lineText) {
                $linePPr = $this->cloneParagraphPropertiesForLine($xpath, $pPr, $idx, $lineCount);
                if ($idx === 0) {
                    while ($p->firstChild) {
                        $p->removeChild($p->firstChild);
                    }
                    $this->applyListFormattingToParagraph($dom, $xpath, $p, $linePPr instanceof DOMElement ? $linePPr : null, $firstRPr, $lineText, $inTable);
                } else {
                    $newP = $dom->createElementNS(self::NS_A, 'a:p');
                    $this->applyListFormattingToParagraph($dom, $xpath, $newP, $linePPr instanceof DOMElement ? $linePPr : null, $firstRPr, $lineText, $inTable);
                    $parentTxBody->insertBefore($newP, $p->nextSibling);
                    $p = $newP;
                }
            }
        }

        return $dom->saveXML();
    }

    /**
     * Format paragraph bullets, numbered hanging indents, and justification in DrawingML XML.
     */
    protected function applyListFormattingToParagraph(
        DOMDocument $dom,
        DOMXPath $xpath,
        DOMElement $p,
        ?DOMElement $pPr,
        ?\DOMNode $rPr,
        string $text,
        bool $inTable
    ): void {
        $hasTemplateBullet = $pPr instanceof DOMElement && $xpath->query('./a:buChar', $pPr)->length > 0;

        if ($hasTemplateBullet) {
            $trimmed = trim($text);
            if ($trimmed === '' || $trimmed === '-') {
                $pPr->removeAttribute('marL');
                $pPr->removeAttribute('indent');
                foreach ($xpath->query('./a:buFont|./a:buChar', $pPr) as $node) {
                    $pPr->removeChild($node);
                }
                $this->finalizePPrOrder($xpath, $pPr);
                $p->appendChild($pPr);
                $this->appendRunToParagraph($dom, $p, $rPr, $text);

                return;
            }

            $cleanText = preg_replace('/^\s*[-•●*]\s+/u', '', $text) ?? $text;
            $this->finalizePPrOrder($xpath, $pPr);
            $p->appendChild($pPr);
            $this->appendRunToParagraph($dom, $p, $rPr, $cleanText);

            return;
        }

        $ensurePPr = function () use ($dom, &$pPr): DOMElement {
            if (! $pPr instanceof DOMElement) {
                $pPr = $dom->createElementNS(self::NS_A, 'a:pPr');
            }

            return $pPr;
        };

        $setBullet = function (DOMElement $targetPPr, string $char, int $marL, int $indent) use ($dom, $xpath): void {
            $targetPPr->setAttribute('marL', (string) $marL);
            $targetPPr->setAttribute('indent', (string) $indent);
            foreach ($xpath->query('./a:buFont|./a:buChar', $targetPPr) as $old) {
                $targetPPr->removeChild($old);
            }
            $buFont = $dom->createElementNS(self::NS_A, 'a:buFont');
            $buFont->setAttribute('typeface', 'Arial');
            $buChar = $dom->createElementNS(self::NS_A, 'a:buChar');
            $buChar->setAttribute('char', $char);
            $targetPPr->appendChild($buFont);
            $targetPPr->appendChild($buChar);
        };

        if (preg_match('/^\s*○\s+(.+)$/u', $text, $m)) {
            $targetPPr = $ensurePPr();
            $setBullet($targetPPr, '○', 548640, -200000);
            $this->finalizePPrOrder($xpath, $targetPPr);
            $p->appendChild($targetPPr);
            $this->appendRunToParagraph($dom, $p, $rPr, $m[1]);

            return;
        }

        if (preg_match('/^\s*[•●]\s+(.+)$/u', $text, $m)) {
            $targetPPr = $ensurePPr();
            $isSubIndented = $inTable && (str_starts_with($text, '  •') || str_starts_with($text, '  ●'));
            $marL = $isSubIndented ? 457200 : ($inTable ? 342900 : 457200);
            $indent = $isSubIndented ? -228600 : ($inTable ? -171450 : -228600);
            $bulletChar = str_contains($text, '●') ? '●' : '•';
            $setBullet($targetPPr, $bulletChar, $marL, $indent);
            $this->finalizePPrOrder($xpath, $targetPPr);
            $p->appendChild($targetPPr);
            $this->appendRunToParagraph($dom, $p, $rPr, $m[1]);

            return;
        }

        if (preg_match('/^\s*-\s+(.+)$/u', $text, $m)) {
            $targetPPr = $ensurePPr();
            $marL = $inTable ? 342900 : 457200;
            $indent = $inTable ? -171450 : -228600;
            $setBullet($targetPPr, '-', $marL, $indent);
            if ($inTable && mb_strlen($m[1]) > 55 && ! $targetPPr->hasAttribute('algn')) {
                $targetPPr->setAttribute('algn', 'just');
            }
            $this->finalizePPrOrder($xpath, $targetPPr);
            $p->appendChild($targetPPr);
            $this->appendRunToParagraph($dom, $p, $rPr, $m[1]);

            return;
        }

        if (preg_match('/^(\d+\.)\s+(.+)$/u', $text, $m)) {
            $targetPPr = $ensurePPr();
            $targetPPr->setAttribute('marL', '381000');
            $targetPPr->setAttribute('indent', '-266700');
            foreach ($xpath->query('./a:tabLst', $targetPPr) as $old) {
                $targetPPr->removeChild($old);
            }
            $tabLst = $dom->createElementNS(self::NS_A, 'a:tabLst');
            $tab = $dom->createElementNS(self::NS_A, 'a:tab');
            $tab->setAttribute('pos', '381000');
            $tab->setAttribute('algn', 'l');
            $tabLst->appendChild($tab);
            $targetPPr->appendChild($tabLst);
            $this->finalizePPrOrder($xpath, $targetPPr);
            $p->appendChild($targetPPr);
            $this->appendSingleRun($dom, $p, $rPr, $m[1]."\t");
            $this->appendRunToParagraph($dom, $p, $rPr, $m[2]);

            return;
        }

        if ($inTable && str_starts_with(trim($text), 'Lab darah:')) {
            $targetPPr = $ensurePPr();
            $targetPPr->setAttribute('algn', 'just');
        }

        if ($pPr instanceof DOMElement) {
            $this->finalizePPrOrder($xpath, $pPr);
            $p->appendChild($pPr);
        }

        $this->appendRunToParagraph($dom, $p, $rPr, $text);
    }

    /**
     * Reorder child elements of <a:pPr> to comply with ECMA-376 DrawingML CT_TextParagraphProperties sequence.
     */
    protected function finalizePPrOrder(DOMXPath $xpath, DOMElement $pPr): void
    {
        $order = [
            'lnSpc', 'spcBef', 'spcAft',
            'buClrTx', 'buClr', 'buSzTx', 'buSzPct', 'buSzPts',
            'buFontTx', 'buFont', 'buNone', 'buAutoNum', 'buChar', 'buBlip',
            'tabLst', 'defRPr', 'extLst',
        ];

        $children = [];
        while ($pPr->firstChild) {
            $child = $pPr->firstChild;
            $pPr->removeChild($child);
            if ($child instanceof DOMElement) {
                $children[] = $child;
            }
        }

        usort($children, static function (DOMElement $a, DOMElement $b) use ($order): int {
            $posA = array_search($a->localName, $order, true);
            $posB = array_search($b->localName, $order, true);
            $idxA = $posA === false ? 999 : $posA;
            $idxB = $posB === false ? 999 : $posB;

            return $idxA <=> $idxB;
        });

        foreach ($children as $child) {
            $pPr->appendChild($child);
        }
    }

    /**
     * Clone paragraph properties for expanded multi-line placeholders so section spacing only pads boundaries.
     */
    protected function cloneParagraphPropertiesForLine(
        DOMXPath $xpath,
        ?\DOMNode $pPr,
        int $lineIndex,
        int $totalLines
    ): ?\DOMNode {
        if (! $pPr) {
            return null;
        }

        $cloned = $pPr->cloneNode(true);
        if (! $cloned instanceof DOMElement || $totalLines <= 1) {
            return $cloned;
        }

        if ($lineIndex > 0) {
            foreach ($xpath->query('./a:spcBef', $cloned) as $spcBef) {
                $cloned->removeChild($spcBef);
            }
        }

        if ($lineIndex < $totalLines - 1) {
            $spcPts = $xpath->query('./a:spcAft/a:spcPts', $cloned)->item(0);
            if ($spcPts instanceof DOMElement && (int) $spcPts->getAttribute('val') > 100) {
                $spcPts->setAttribute('val', '100');
            }
        }

        return $cloned;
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
        $isAlreadyBold = $rPr instanceof DOMElement && $rPr->getAttribute('b') === '1';
        $pattern = '/^(Keluhan Utama\s*:|Riwayat Penyakit Sekarang\s*:|Riwayat Alergi\s*:|Riwayat Sosial\s*:|•\s+Keadaan Umum\b|•\s+GCS\b|A\/I\/C\/D\b|KU\s*:|RPS\s*:|RPD\s*:|Riwayat MRS\s*:|RPK\s*:|RPO\s*:|R\.\s*Alergi\s*:|R\.\s*Sosial\s*:|Keadaan Umum\s*:|Kesadaran\s*:|Keadaan Sakit\s*:|GCS\s*:|TTV$|(?:Kepala \/ Leher|Thorax|Abdomen|Ekstremitas)(?=\s*→|\s*$)|Lab darah(?:\s*\(lanjutan\))?:|Darah Lengkap\s*:|Kimia Darah\s*:|Lab Urine\s*:|EKG\s*:|CXR:|ASI\s*:|Susu Formula \(SUFOR\)\s*:|MPASI\s*:|Makanan keluarga\s*:|Motorik kasar\s*:|Motorik halus\s*:|Kemampuan berbicara\s*:|Kemampuan sosial\s*:|BB\/U\s*:|PB\/U\s*:|TB\/U\s*:|BB\/PB\s*:|BB\/TB\s*:|IMT\/U\s*:|Kesan\s*:|Metode pengambilan spesimen urine\s*:|Foto thorax[^\n:]*)(.*)$/u';

        if (! $isAlreadyBold && preg_match($pattern, $text, $m)) {
            $boldRPr = $rPr ? $rPr->cloneNode(true) : $dom->createElementNS(self::NS_A, 'a:rPr');
            if ($boldRPr instanceof DOMElement) {
                $boldRPr->setAttribute('b', '1');
            }
            $this->appendSingleRun($dom, $p, $boldRPr, $m[1]);
            if ($m[2] !== '') {
                $this->appendSingleRun($dom, $p, $rPr, $m[2]);
            }

            return;
        }

        $this->appendSingleRun($dom, $p, $rPr, $text);
    }

    protected function appendSingleRun(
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

            $latinNode = $xpath->query('.//a:latin[@typeface]', $dom)->item(0);
            $typeface = $latinNode instanceof DOMElement ? trim($latinNode->getAttribute('typeface')) : 'Arial';
            $fontFamily = str_contains(strtolower($typeface), 'times')
                ? "'Times New Roman', Times, serif"
                : 'Arial, Helvetica, sans-serif';

            $slides[] = [
                'number' => $index + 1,
                'label' => $label ?: ('Slide '.($index + 1)),
                'bg' => $slideBg,
                'font_family' => $fontFamily,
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

        $bodyPr = $xpath->query('./p:txBody/a:bodyPr', $sp)->item(0);
        $anchor = $bodyPr instanceof DOMElement ? $bodyPr->getAttribute('anchor') : '';
        $valign = $anchor === 'ctr' ? 'middle' : 'top';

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
            'valign' => $valign,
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
        $rowHeights = [];
        foreach ($xpath->query('./a:tr', $tbl) as $tr) {
            if (! $tr instanceof DOMElement) {
                continue;
            }
            $rowHeights[] = max(1, (int) $tr->getAttribute('h'));
            $rowCells = [];
            foreach ($xpath->query('./a:tc', $tr) as $tc) {
                if (! $tc instanceof DOMElement) {
                    continue;
                }
                if ($tc->getAttribute('hMerge') === '1' || $tc->getAttribute('vMerge') === '1') {
                    continue;
                }

                $tcPr = $xpath->query('./a:tcPr', $tc)->item(0);
                $anchor = $tcPr instanceof DOMElement ? ($tcPr->getAttribute('anchor') ?: 't') : 't';
                $valign = $anchor === 'ctr' ? 'middle' : 'top';

                $lnClrNode = $xpath->query('./a:tcPr/a:lnL/a:solidFill/a:srgbClr', $tc)->item(0);
                $borderColor = $lnClrNode instanceof DOMElement ? ('#'.$lnClrNode->getAttribute('val')) : '#000000';

                $fillNode = $xpath->query('./a:tcPr/a:solidFill/a:srgbClr', $tc)->item(0);
                $cellBg = $fillNode instanceof DOMElement ? ('#'.$fillNode->getAttribute('val')) : '#FFFFFF';

                $rowCells[] = [
                    'colspan' => max(1, (int) ($tc->getAttribute('gridSpan') ?: 1)),
                    'rowspan' => max(1, (int) ($tc->getAttribute('rowSpan') ?: 1)),
                    'bg' => $cellBg,
                    'valign' => $valign,
                    'border_color' => $borderColor,
                    'lines' => $this->extractPreviewParagraphs($xpath, $tc),
                ];
            }
            $rows[] = $rowCells;
        }

        $totalRowH = array_sum($rowHeights) ?: 1;
        $rowPercents = array_map(static fn ($rh) => round(($rh / $totalRowH) * 100, 2), $rowHeights);

        return [
            'type' => 'table',
            'left' => round(($x / $canvasW) * 100, 2),
            'top' => round(($y / $canvasH) * 100, 2),
            'width' => round(($w / $canvasW) * 100, 2),
            'height' => round(($h / $canvasH) * 100, 2),
            'cols' => $colPercents,
            'row_heights' => $rowPercents,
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
            $spcBefNode = $pPr instanceof DOMElement ? $xpath->query('./a:spcBef/a:spcPts', $pPr)->item(0) : null;
            $spcAftNode = $pPr instanceof DOMElement ? $xpath->query('./a:spcAft/a:spcPts', $pPr)->item(0) : null;
            $spcBefPt = $spcBefNode instanceof DOMElement ? round(((int) $spcBefNode->getAttribute('val')) / 100, 1) : 0.0;
            $spcAftPt = $spcAftNode instanceof DOMElement ? round(((int) $spcAftNode->getAttribute('val')) / 100, 1) : 0.0;

            $marLEmu = $pPr instanceof DOMElement && $pPr->hasAttribute('marL') ? (int) $pPr->getAttribute('marL') : 0;
            $indentEmu = $pPr instanceof DOMElement && $pPr->hasAttribute('indent') ? (int) $pPr->getAttribute('indent') : 0;
            $buCharNode = $pPr instanceof DOMElement ? $xpath->query('./a:buChar', $pPr)->item(0) : null;
            $buChar = $buCharNode instanceof DOMElement ? $buCharNode->getAttribute('char') : '';

            $runs = [];
            foreach ($xpath->query('./a:r', $p) as $r) {
                if (! $r instanceof DOMElement) {
                    continue;
                }
                $runRPr = $xpath->query('./a:rPr', $r)->item(0);
                $runClr = $xpath->query('./a:rPr/a:solidFill/a:srgbClr', $r)->item(0);
                $runText = '';
                foreach ($xpath->query('./a:t', $r) as $t) {
                    $runText .= $t->nodeValue;
                }
                $runs[] = [
                    'text' => $runText,
                    'bold' => $runRPr instanceof DOMElement && $runRPr->getAttribute('b') === '1',
                    'italic' => $runRPr instanceof DOMElement && $runRPr->getAttribute('i') === '1',
                    'color' => $runClr instanceof DOMElement ? ('#'.$runClr->getAttribute('val')) : '#000000',
                ];
            }

            $listMarker = '';
            $indentLeftPt = 0.0;
            $markerWidthPt = 0.0;
            $displayRuns = $runs;

            if ($buChar !== '') {
                $listMarker = $buChar;
                $indentLeftPt = max(0.0, round(($marLEmu + $indentEmu) / 12700, 1));
                $markerWidthPt = $indentEmu < 0 ? round(abs($indentEmu) / 12700, 1) : 14.0;
            } elseif ($marLEmu > 0 && preg_match('/^(\d+\.)\t(.*)$/us', $text, $m)) {
                $listMarker = $m[1];
                $indentLeftPt = max(0.0, round(($marLEmu + $indentEmu) / 12700, 1));
                $markerWidthPt = $indentEmu < 0 ? round(abs($indentEmu) / 12700, 1) : 20.0;
                $displayRuns = $this->stripPrefixFromRuns($runs, '/^\d+\.\t/u');
            } elseif ($marLEmu === 0) {
                if (preg_match('/^(\s*)○\s+(.+)$/u', $text, $m)) {
                    $listMarker = '○';
                    $indentLeftPt = 20.0;
                    $markerWidthPt = 14.0;
                    $displayRuns = $this->stripPrefixFromRuns($runs, '/^\s*○\s+/u');
                } elseif (preg_match('/^(\s*)[•●]\s+(.+)$/u', $text, $m)) {
                    $listMarker = str_contains($text, '●') ? '●' : '•';
                    $indentLeftPt = strlen($m[1]) >= 2 ? 12.0 : 0.0;
                    $markerWidthPt = 14.0;
                    $displayRuns = $this->stripPrefixFromRuns($runs, '/^\s*[•●]\s+/u');
                } elseif (preg_match('/^(\s*)-\s+(.+)$/u', $text, $m)) {
                    $listMarker = '-';
                    $indentLeftPt = 12.0;
                    $markerWidthPt = 14.0;
                    $displayRuns = $this->stripPrefixFromRuns($runs, '/^\s*-\s+/u');
                } elseif (preg_match('/^(\d+\.)\s+(.+)$/u', $text, $m)) {
                    $listMarker = $m[1];
                    $indentLeftPt = 4.0;
                    $markerWidthPt = 20.0;
                    $displayRuns = $this->stripPrefixFromRuns($runs, '/^\d+\.\s+/u');
                }
            }

            $list[] = [
                'text' => $text,
                'bold' => $rPr instanceof DOMElement && $rPr->getAttribute('b') === '1',
                'italic' => $rPr instanceof DOMElement && $rPr->getAttribute('i') === '1',
                'align' => $pPr instanceof DOMElement ? ($pPr->getAttribute('algn') ?: 'l') : 'l',
                'size_pt' => $szRaw > 0 ? round($szRaw / 100, 1) : 14,
                'color' => $clrNode instanceof DOMElement ? ('#'.$clrNode->getAttribute('val')) : '#000000',
                'space_before_pt' => $spcBefPt,
                'space_after_pt' => $spcAftPt,
                'list_marker' => $listMarker,
                'indent_left_pt' => $indentLeftPt,
                'marker_width_pt' => $markerWidthPt,
                'runs' => $runs,
                'display_runs' => $displayRuns,
            ];
        }

        return $list;
    }

    /**
     * Remove a leading list marker regex from the beginning of preview runs while preserving formatting.
     *
     * @param  array<int, array<string, mixed>>  $runs
     * @return array<int, array<string, mixed>>
     */
    protected function stripPrefixFromRuns(array $runs, string $pattern): array
    {
        if ($runs === []) {
            return [];
        }

        $firstText = (string) ($runs[0]['text'] ?? '');
        $stripped = preg_replace($pattern, '', $firstText, 1);
        if ($stripped === null) {
            return $runs;
        }

        $runs[0]['text'] = $stripped;
        if ($runs[0]['text'] === '' && count($runs) > 1) {
            array_shift($runs);
        }

        return $runs;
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
            'exam_date_day_short' => 'Senin, 23/11/2026',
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
            'exam_head_neck' => "•   A/I/C/D : -/-/-/+\n•   Pembesaran kelenjar tiroid D/S: -/-\n•   Deviasi trakea : -",
            'exam_thorax' => "•   Cor\n    ○   I : Abnormalitas dinding dada (-), ictus cordis tidak nampak\n    ○   P : Ictus cordis tidak teraba\n    ○   P : Pembesaran batas jantung (-)\n    ○   A : S1/S2 tunggal, murmur (-), gallop (-)\n•   Pulmo\n    ○   I : Gerak dinding dada simetris, retraksi intercostal (-)\n    ○   P : Fremitus raba sama D/S, gerak nafas dada sama\n    ○   P : Sonor (+/+)\n    ○   A : Vesikuler (+/+), Rhonchi (-/-), Wheezing (-/-)",
            'exam_abdomen' => "•   I : Distended (-), simetris (+), scar (-)\n•   A : Bising usus (+) normal\n•   P : Undulasi (-), shifting dullness (-)\n•   P : Redup (-), massa (-), hepatomegaly (-), splenomegaly (-), nyeri tekan epigastrium (-)",
            'exam_extremities' => "•   Turgor kulit normal\n•   Ekstremitas atas: Akral hangat kering merah, CRT <2 detik, edema (-/-)\n•   Ekstremitas bawah: Akral hangat kering merah, CRT <2 detik, edema (-/-)",
            'supporting_exam' => 'Hiperglikemia berat (>600 mg/dL), hiponatremia (120 mmol/L), hipokalemia (2.7 mmol/L).',
            'lab_blood_table' => "HEMATOLOGI & KIMIA DARAH (Contoh)\n• Hemoglobin: 12.7 g/dL\n• Hematokrit: 34.3 % (L)\n• Leukosit: 9.58 10^3/uL\n• Trombosit: 478 10^3/uL (H)\n• MCV: 74.7 fL (L)\n• Glukosa Darah Cito: >600 mg/dL (HH)\n• Natrium Darah: 120 mmol/L (L)\n• Kalium Darah: 2.7 mmol/L (LL)",
            'lab_blood_summary' => "- Hematokrit 34.3 (L)\n- Eosinofil 1.4 (L)\n- Jumlah trombosit 478 (H)\n- MCV 74.7 (L)\n- RDW-SD 32.5 (L)",
            'lab_chemistry_summary' => "- GDA >600 (H)\n- Kalium Darah 2.7 (L)\n- Natrium Darah 120 (L)",
            'lab_blood_impression' => 'Mikrositosis tanpa anemia, disertai trombositosis dan penurunan hematokrit ringan. Jumlah leukosit dan hitung jenis leukosit secara umum dalam batas normal. Hiperglikemia berat (>600 mg/dL), hiponatremia (Na 120 mmol/L), dan hipokalemia (K 2,7 mmol/L).',
            'lab_urine_table' => "URINALISA LENGKAP (Contoh)\n• Warna: Kuning Keruh\n• Leukosit: 3+ | Nitrit: Negatif\n• Protein: 1+ | Glukosa: 4+\n• Eritrosit: 2+ | Albumin: 150 (H)\n• Sedimen Leukosit: 8576.2 /uL (H)\n• Bakteri: 51674.6 /uL (H)\n• Jamur: 142.1 /uL (H)",
            'lab_urine_summary' => "• Albumin 150 (H)\n• Leukosit 8576.2 (H)\n• Bakteri 51674.6 (H)\n• Jamur 142.1 (H)",
            'lab_urine_impression' => 'Leukosituria dan bakteriuria mengarah pada dugaan ISK disertai glukosuria (4+) dan proteinuria (1+).',
            'ekg_image_note' => 'Slot Gambar EKG IGD',
            'ekg_findings' => "• Heart Rate: 99 kali/menit\n• Rhythm: Irama sinus\n• Axis: -16° (deviasi aksis kiri ringan)\n• Interval PR: 180 ms (normal)\n• Durasi QRS: 94 ms (normal)\n• Interval QT/QTc: 386/454 ms\n• ST-T: Tidak tampak elevasi segmen ST yang jelas.",
            'cxr_image_note' => 'Slot Gambar CXR IGD',
            'cxr_findings' => "• Airway: Trachea kesan di tengah\n• Bone: Tulang tampak baik\n• Cor: Ukuran dan bentuk normal\n• Diaphragm: Hemidiafragma kanan kiri baik\n• Pulmo: Tak tampak infiltrat\n• Kesan: Normal tak tampak kelainan",
            'problem_id_subjective_1' => "KU : Lemas seluruh badan\nRPS :\n- Lemas seluruh badan selama 3 hari yang semakin parah terus terusan\n- Pasien mengeluhkan gemetar dan lemas hingga tidak bisa berjalan, pusing, sesak, nyeri dada, dan batuk.\n- Mual muntah selama 2 hari\n- Gatal di kulit di bagian punggung dan paha atas\n- Kencing pasien berwarna keruh dan sering BAK.",
            'problem_id_objective_1' => "Keadaan Umum : Lemas\nGCS : 456\nTTV\n  •  TD : 105/79 mmHg\n  •  Nadi : 119x/menit\n  •  RR : 22x/menit\n  •  SpO2 : 98% FA\n  •  Suhu : 37°C dengan thermogun\n\nKepala / Leher → Dyspneu +\nEkstremitas → Ditemukan gambaran seperti tinea pada bagian paha\n\nLab darah: Mikrositosis tanpa anemia, disertai trombositosis dan penurunan hematokrit ringan. Jumlah leukosit dan hitung jenis leukosit secara umum dalam batas normal.",
            'temporary_problem_list' => "1. Hiperglikemia berat (GDA >600 mg/dL)\n2. Hipokalemia (K 2,7 mmol/L)\n3. Hiponatremia (Na 120 mmol/L)\n4. Mual dan muntah\n5. Penurunan BB drastis (87 kg ke 53 kg)\n6. Polidipsia, poliuria, nokturia\n7. Sesak napas (dyspnea) & gatal-gatal",
            'permanent_problem_list' => "DM hiperglikemi\n- Penurunan BB, sering haus, BAK malam 3-4x, DM tidak terkontrol, GDS >600\nISK\n- Kencing keruh, bakteri urine (51674)\nHiponatremia\n- Mual muntah cairan, Na 120\nHipokalemia\n- Mual muntah cairan, K 2,7\nTinea corporis\n- Gatal-gatal, gambaran tinea di paha",
            'problem_id_subjective_2' => "- Penurunan BB dari 87 dari 6 bulan lalu hingga 53\n- Rasa haus meningkat\n- Kencing terus-terusan yang keruh tetapi tidak nyeri, kencing sampe kebangun malam 3-4 kali, siang hari juga sering BAK\nRPD : DM tidak terkontrol\nRPK : tidak didapatkan\nRPO : Pasien lupa\nR. Alergi : Disangkal\nR. Sosial : pasien sedang tidak bekerja, pasien tinggal dengan 2 anak dan suami.",
            'problem_id_objective_2' => "Lab Urine: Leukosituria dan bakteriuria mengarah pada dugaan ISK disertai glukosuria (4+) dan proteinuria (1+).\n\nEKG:\n- HR: 99 kali/menit, irama sinus, axis -16°, PR 180 ms, QRS 94 ms, QTc 454 ms.\n\nCXR:\n- Airway, Cor, dan Pulmo dalam batas normal.",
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

    public function buildSamplePediatricPlaceholders(): array
    {
        $calc = $this->whoChartService->calculate('L', 0, 7, 14, 8.5, 70.0);

        return array_merge($this->buildSamplePlaceholders(), [
            'pediatric_case_title' => 'Kasus 1',
            'patient_name' => 'An. A.J.K',
            'pediatric_age_dob' => '7 bulan 14 hari / 28 April 2026',
            'gender' => 'Laki-laki',
            'patient_address' => 'KAPAS LOR 2 NO.27.',
            'mother_name' => 'Ny. S.M',
            'mother_age' => '36 tahun',
            'mother_education' => 'SMP',
            'mother_occupation' => 'IRT',
            'father_name' => 'Tn. R',
            'father_age' => '36 tahun',
            'father_education' => 'SMP',
            'father_occupation' => 'Teknisi AC',
            'chief_complaint' => 'BAB cair',
            'anamnesis_type' => 'Heteroanamnesis (Ibu & ayah pasien)',
            'hpi_pediatric_1' => "• Pasien datang ke IGD RSMS diantar oleh ibu dengan keluhan bab cair sejak 4 jam SMRS, dengan frekuensi BAB sebanyak 7 kali. Konsistensi feses cair, disertai lendir (+) dan ampas (+), tanpa disertai darah (-).\n• Keluhan disertai demam yang dirasakan ibu sejak pagi hari di rumah (4 jam SMRS), tetapi suhu tubuh belum sempat diukur. Saat tiba di IGD, suhu pasien terukur sebesar 39,5°C. Riwayat kejang selama demam disangkal.\n• Selain itu, pasien mengalami muntah sebanyak 3 kali sejak 4 jam SMRS. Muntahan berupa cairan berwarna putih menyerupai susu, tanpa campuran makanan, lendir, maupun darah.\n• Riwayat konsumsi makanan baru maupun pergantian susu formula dalam waktu dekat disangkal.\n• Ibu pasien menyatakan bahwa pasien mulai tampak lemas sejak pukul 09.00. Menjelang keberangkatan ke IGD, pasien tampak semakin lemas, namun masih memberikan respons saat diajak berkomunikasi.",
            'hpi_pediatric_2' => "• Sejak mengalami keluhan, nafsu makan dan minum pasien mengalami penurunan. Pasien menjadi lebih rewel dan sulit diberikan asupan karena sering muntah.\n• Frekuensi dan volume BAK selama sakit sulit dinilai karena popok pasien bercampur dengan feses. Namun, menurut ibu, popok terasa lebih ringan dibandingkan biasanya, sehingga dicurigai terdapat penurunan jumlah urine.\n• Keluhan penyerta berupa batuk, pilek, sesak napas, keluarnya sekret dari telinga, dan ruam pada kulit disangkal.",
            'pmh_allergy_pediatric' => "• Riwayat keluhan serupa sebelumnya disangkal.\n• Riwayat alergi makanan dan obat-obatan disangkal.",
            'medications' => 'Sekitar 3,5 jam SMRS, pasien sempat dibawa berobat ke klinik dan mendapatkan terapi berupa obat puyer dan sirup. Obat telah diberikan sebanyak 1 kali, tetapi belum menunjukkan perbaikan.',
            'family_history' => "• Riwayat anggota keluarga dengan keluhan serupa disangkal.\n• Riwayat penyakit kronis maupun penyakit infeksi menahun dalam keluarga, seperti tuberkulosis (TB), disangkal.",
            'hospitalization_surgery_history' => "• Riwayat menjalani rawat inap (MRS) disangkal.\n• Riwayat tindakan operasi sebelumnya disangkal.",
            'immunization_history' => 'Menurut keterangan Ibu pasien, pasien hanya diberikan imunisasi hepatitis B saat lahir. Imunisasi lainnya tidak dilakukan karena ibu khawatir anaknya akan sakit setelah imunisasi.',
            'prenatal_history' => 'Ibu pasien rutin kontrol ANC di puskesmas, rutin minum vitamin selama kehamilan. Tidak ada riwayat hipertensi, diabetes melitus, maupun anemia selama kehamilan.',
            'natal_history' => 'Pasien lahir secara spontan pervaginam di bidan pada usia kehamilan 38–39 minggu, dengan berat badan lahir (BBL) 3.000 gram dan panjang badan lahir (PBL) 50 cm. Segera setelah dilahirkan, pasien langsung menangis kuat.',
            'neonatal_history' => 'Kebiruan (-), Kuning (-), perawatan NICU (-).',
            'feeding_asi' => 'Pasien mendapatkan ASI sejak lahir hingga usia 1 hari (on demand). Pemberian ASI dihentikan karena produksi ASI ibu tidak keluar.',
            'feeding_sufor' => 'Pasien mendapatkan susu formula sejak lahir hingga saat ini (on demand), volume sekitar 120 mL per botol dan takaran 3 sendok susu.',
            'feeding_mpasi' => 'MPASI mulai diberikan sejak usia 6 bulan hingga saat ini, frekuensi 2 kali sehari sekitar 2 sendok makan berupa bubur tim dan bubur instan.',
            'feeding_family' => 'Pasien belum mendapatkan makanan keluarga.',
            'dev_gross_motor' => 'Saat ini pasien sudah mampu merangkak dan berdiri dengan berpegangan pada benda di sekitarnya.',
            'dev_fine_motor' => 'Pasien mampu menggenggam benda menggunakan kedua tangannya.',
            'dev_speech' => 'Pasien sudah mampu mengucapkan beberapa suku kata sederhana, seperti “ma”, “pa”, dan “mba”.',
            'dev_social' => 'Pasien mampu menoleh ketika dipanggil serta menunjukkan respons sosial berupa tersenyum.',
            'social_history' => "• Pasien merupakan anak ketiga dari tiga bersaudara.\n• Pasien tinggal bersama kedua orang tua dan dua kakaknya dalam satu rumah.\n• Kondisi tempat tinggal: Rumah memiliki ventilasi dan pencahayaan matahari yang cukup.\n• Sumber air minum: Berasal dari PDAM.",
            'general_condition' => 'Lemah',
            'gcs' => 'GCS E3V2M4 (9)',
            'igd_ttv_bullets' => "• Suhu : 39.5 C (aksila)\n• HR : 180 x/menit, reguler, kuat angkat\n• RR : 34x/menit, reguler\n• SpO2 : 87 % free air → 96 % dengan simple mask",
            'exam_head_neck' => "• A/I/C/D : -/-/-/+\n• Mata : cowong (+/+), edema palpebra -/-, sekret -/-\n• Pernapasan cuping hidung (+)",
            'exam_thorax' => "•   Cor\n    ○   I : Abnormalitas dinding dada (-), ictus cordis tidak tampak\n    ○   P : Ictus cordis tidak teraba\n    ○   P : Pembesaran batas jantung (-)\n    ○   A : S1/S2 tunggal, murmur (-), gallop (-)\n•   Pulmo\n    ○   I : Gerak dinding dada simetris, retraksi dinding dada (+/+)\n    ○   P : Fremitus raba simetris D/S, fremitus suara simetris D/S\n    ○   P : Sonor/sonor\n    ○   A : Vesikuler/vesikuler +/+, rhonki -/- , wheezing -/-",
            'exam_abdomen' => "• I : Distensi abdomen (-), simetris (+)\n• A : Bising usus meningkat\n• P (Perkusi) : Timpani (+)\n• P (Palpasi) : Soefl (+), Turgor kulit menurun (+)",
            'exam_extremities' => "• Ekstremitas atas : Akral hangat kering merah, CRT > 2 detik, edema (-/-)\n• Ekstremitas bawah : Akral hangat kering merah, CRT > 2 detik, edema (-/-)",
            'ward_name' => 'SERUNI',
            'ward_general_condition' => 'Baik',
            'ward_gcs' => 'Compos Mentis pGCS E4V5M6 (15)',
            'ward_illness_severity' => 'Sedang',
            'ward_ttv_bullets' => "• TD : 90/55 mmHg (lengan kanan)\n• Suhu : 37.9 C (aksila)\n• Nadi : 126x/menit, reguler, kuat angkat, arteri radialis dextra\n• RR : 38x/menit, reguler, tidak ada penggunaan otot bantu napas\n• SpO2 : 98% free air",
            'weight_kg' => '8.5',
            'height_cm' => '70',
            'head_circumference_cm' => '45',
            'muac_cm' => '17',
            'ward_exam_head_neck' => "• A/I/C/D : -/-/-/-\n• Mata : cowong (+/+), edema palpebra -/-, sekret -/-\n• Mukosa bibir kering (-), sianosis (-), pucat (-)\n• Faring hiperemi (-), nyeri (-), Tonsil T1/T1",
            'ward_exam_thorax' => "•   Cor\n    ○   I : Abnormalitas dinding dada (-), ictus cordis tidak tampak\n    ○   A : S1/S2 tunggal, murmur (-), gallop (-)\n•   Pulmo\n    ○   I : Gerak dinding dada simetris, retraksi dinding dada (-/-)\n    ○   A : Vesikuler/vesikuler +/+, rhonki -/-, wheezing -/-",
            'ward_exam_abdomen' => "• I : Distensi abdomen (-), simetris (+)\n• A : Bising usus meningkat 37 x/menit (+)\n• P (Perkusi) : Timpani (+), asites (-)\n• P (Palpasi) : Soefl (+), turgor kulit menurun (-)",
            'ward_exam_extremities' => "• Ekstremitas atas : Akral hangat kering merah, CRT <2 detik, edema (-/-)\n• Ekstremitas bawah : Akral hangat kering merah, CRT <2 detik, edema (-/-)",
            'ward_exam_genitalia' => "• Pasien terpasang kateter urine.\n• Tampak ekskoriasi pada orifisium uretra eksternum.",
            'ward_exam_genitalia_detail' => 'Tampak kateter urin terpasang melalui orifisium uretra eksternum. Tampak kemerahan (eritema) disertai lesi lecet superfisial pada area sekitar orifisium uretra eksternum, tanpa disertai edema.',
            'patient_physical_exam_note' => 'Tampak kateter urin terpasang melalui orifisium uretra eksternum. Tampak kemerahan (eritema) disertai lesi lecet superfisial pada area sekitar orifisium uretra eksternum, tanpa disertai edema.',
            'physical_exam_image_note' => 'Foto Pemeriksaan Fisik Pasien',
            'pediatric_summary_banner' => 'An. A. J. K. / 7 bulan 14 hari / Laki-laki / BB 8,5 kg / PB 70 cm',
            'bb_u_range' => (string) $calc['bb_u']['range'],
            'bb_u_status' => (string) $calc['bb_u']['status'],
            'pb_u_label' => (string) $calc['pb_u']['indicator'],
            'pb_u_range' => (string) $calc['pb_u']['range'],
            'pb_u_status' => (string) $calc['pb_u']['status'],
            'bb_pb_label' => (string) $calc['bb_pb']['indicator'],
            'bb_pb_range' => (string) $calc['bb_pb']['range'],
            'bb_pb_status' => (string) $calc['bb_pb']['status'],
            'lab_blood_impression_numbered' => "1. Eosinofil 0,2% — rendah: Eosinopenia relatif.\n2. Neutrofil 66,6% — tinggi: Neutrofilia relatif.\n3. Limfosit 23,0% — rendah: Limfopenia relatif.\n4. Monosit 10,2% — tinggi: Monositosis relatif.\n5. Monosit# 0,97 × 10³/µL — tinggi: Monositosis absolut.\n6. Glukosa darah 151 mg/dL — tinggi: Hiperglikemia.\n7. Natrium 155 mmol/L — tinggi: Hipernatremia.",
            'lab_urine_impression_1' => "1. Warna urine kuning tua keruh — abnormal.\n2. Berat jenis 1,036 — tinggi: Urine pekat (dehidrasi).\n3. Protein urine 2+ — positif: Proteinuria.\n4. Eritrosit urine 1+ — positif: Hematuria.\n5. Kreatinin urine 50 mg/dL — rendah.\n6. Leukosit sedimen 139,6/µL — tinggi: Leukosituria.",
            'lab_urine_impression_2' => "1. Silinder 32,20/µL — tinggi: Silindruria.\n2. Silinder hialin 14,39/µL — tinggi.\n3. Silinder patologis 17,81/µL — tinggi.\n4. Bakteri 5.179,3/µL — tinggi: Bakteriuria.\n5. Jamur 2,5/µL — tinggi.\n6. Lendir 1,1/µL — tinggi.",
            'urine_collection_method' => 'Diambil melalui kateter urin',
            'cxr_findings' => "Foto thorax AP\n1. Cor: bentuk dan ukuran tampak normal\n2. Pulmo: Tampak infiltrat di parahilar kanan kiri dan suprahilar kiri, tampak peningkatan bronchovascular pattern di kedua paru.\n3. Trachea kesan di tengah.\n4. Sudut sinus costophrenicus tampak tajam.\nKesan: Bronkopneumonia",
            'pediatric_problem_list' => "• BAB cair\n• Muntah\n• Demam\n• Dehidrasi berat\n• DL → hiperglikemia, hipernatremia\n• UL 1 → Warna urine kuning tua keruh, Protein urine 2+, Eritrosit urine 1+, Leukosit sedimen 139,6/µL, Bakteri 5.179,3/µL",
            'diagnosis' => 'Gastroenteritis Akut',
            'secondary_diagnoses' => 'Bakteriuria susp. Infeksi saluran kemih',
            'complication_diagnoses' => 'Dehidrasi Berat',
            'plan_1_no' => '1',
            'plan_1_problem' => 'Dehidrasi berat',
            'plan_1_diagnostic' => '',
            'plan_1_therapy' => "Inf. Ringer laktat 100ml/kgBB usia < 12 bulan:\n- 30ml/kgBB dalam 1 jam pertama → 255ml dalam 1 jam\n- Dilanjutkan 70ml/kgBB dalam 5 jam → 595 ml dalam 5 jam\n- Berikan oralit sekitar 5 mL/kgBB/jam segera setelah anak mampu minum.\n- Evaluasi ulang setelah 6 jam pada bayi.",
            'plan_1_monitoring' => "• Jika denyut nadi radial masih sangat lemah atau tidak teraba, pemberian 30 mL/kgBB pertama dapat diulang satu kali.\n• Lakukan penilaian ulang kondisi anak setiap 1–2 jam.\n• Pantau tanda-tanda dehidrasi.\n• Pantau keseimbangan cairan (input dan output).",
            'plan_1_education' => "• Jelaskan kondisi pasien dan tujuan terapi kepada orang tua pasien.\n• Segera laporkan jika keluhan memberat.",
            'plan_2_no' => '2',
            'plan_2_problem' => 'Gastroenteritis Akut',
            'plan_2_diagnostic' => '- Feses lengkap',
            'plan_2_therapy' => "Zinc tablet 20 mg 1x1 diberikan selama 10 hari.\n\nInjeksi Ondansetron 0,8 mg IV → (0,1 mg/kgBB/dosis) setiap 12 jam.\n\nInjeksi Paracetamol 90 mg IV → (10-15 mg/kgBB/dosis) diulang tiap 4–6 jam bila demam.",
            'plan_2_monitoring' => "• Pantau keluhan, kesadaran, dan TTV.\n• Pantau respon terhadap terapi.\n• Evaluasi status hidrasi dan respons terhadap terapi rehidrasi.",
            'plan_2_education' => "• Jelaskan kondisi pasien dan tujuan terapi kepada orang tua pasien.\n• Anjurkan pemberian ASI/susu dan makanan sesuai usia secara bertahap.\n• Ajarkan menjaga kebersihan tangan, makanan, dan minuman.",
            'plan_3_no' => '3',
            'plan_3_problem' => 'Bakteriuria susp. ISK',
            'plan_3_diagnostic' => "UL serial\nKultur urine",
            'plan_3_therapy' => "Inj. Ceftriaxone 425 mg IV → (50-100 mg/kgBB/dosis) setiap 12 jam.\n\nPertimbangkan pelepasan kateter",
            'plan_3_monitoring' => "• Pantau keluhan, kesadaran, suhu tubuh, dan TTV.\n• Pantau frekuensi, volume, warna, dan karakteristik urine.\n• Pantau keseimbangan cairan dan produksi urine.\n• Evaluasi ulang urinalisis dan fungsi ginjal.",
            'plan_3_education' => "• Anjurkan pemenuhan kebutuhan cairan sesuai kondisi pasien.\n• Jaga kebersihan area genital dan perawatan kateter.\n• Segera laporkan apabila urine semakin merah atau demam menetap.",
            'plan_4_no' => '4.',
            'plan_4_problem' => 'Ekskoriasi pada orifisium uretra eksternum',
            'plan_4_diagnostic' => '',
            'plan_4_therapy' => "Bersihkan area luka menggunakan NaCl 0,9% atau air bersih secara perlahan.\n\nKeringkan dengan kasa steril secara lembut, hindari menggosok area luka.",
            'plan_4_monitoring' => '',
            'plan_4_education' => '',
        ]);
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
        $isPediatric = $template->slide_count === 24 || str_contains((string) $template->file_path, 'pediatri');

        if ($isPediatric) {
            $chartPaths = $this->whoChartService->renderChartImages($tempDir, 'L', 0, 7, 14, 8.5, 70.0);
            $sampleImages[] = ['path' => $chartPaths['bb_u'], 'caption' => 'WHO BB/U', 'slot' => 'who_bb_u_chart'];
            $sampleImages[] = ['path' => $chartPaths['pb_u'], 'caption' => 'WHO PB/U', 'slot' => 'who_pb_u_chart'];
            $sampleImages[] = ['path' => $chartPaths['bb_pb'], 'caption' => 'WHO BB/PB', 'slot' => 'who_bb_pb_chart'];
        }

        if (function_exists('imagecreatetruecolor')) {
            $sampleImageSlots = $isPediatric
                ? [
                    'physical_exam_image' => 'CONTOH FOTO PEMERIKSAAN FISIK',
                    'lab_blood_image' => 'CONTOH TABEL LAB DL',
                    'lab_urine_image' => 'CONTOH TABEL LAB UL 1',
                    'lab_urine_image_2' => 'CONTOH TABEL LAB UL 2',
                    'cxr_image' => 'CONTOH FOTO THORAX AP',
                ]
                : [
                    'ekg_image' => 'CONTOH GAMBAR EKG IGD',
                    'cxr_image' => 'CONTOH GAMBAR CXR IGD',
                ];

            foreach ($sampleImageSlots as $slot => $label) {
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
            $placeholders = $isPediatric
                ? $this->buildSamplePediatricPlaceholders()
                : $this->buildSamplePlaceholders();
            $this->generateFromData($templateAbsPath, $tempPptx, $placeholders, $sampleImages);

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
