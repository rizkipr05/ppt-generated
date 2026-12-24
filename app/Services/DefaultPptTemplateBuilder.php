<?php

namespace App\Services;

use App\Models\PptTemplate;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

class DefaultPptTemplateBuilder
{
    public const VARIANT_STANDARD_12 = 'standard12';

    public const VARIANT_COMPLETE_15 = 'complete15';

    public const VARIANT_PEDIATRIC_24 = 'pediatric24';

    /**
     * Ensure both official hospital Morning Report templates exist in storage and database.
     */
    public function syncOfficialTemplates(?int $uploadedByUserId = null, bool $forceRebuild = false): void
    {
        $hospitalName = (string) config('ai_soap.hospital.name', 'RSUD Harapan Medika');
        $definitions = $this->officialTemplateDefinitions();
        $paths = array_keys($definitions);

        $existing = PptTemplate::withTrashed()
            ->whereIn('file_path', $paths)
            ->get()
            ->keyBy('file_path');

        if (! $forceRebuild) {
            $allSynced = true;
            foreach ($paths as $path) {
                $row = $existing->get($path);
                $expectedPlaceholders = $definitions[$path]['variant'] === self::VARIANT_PEDIATRIC_24
                    ? self::PEDIATRIC_PLACEHOLDERS
                    : null;
                $placeholderMismatch = $expectedPlaceholders !== null
                    && $row !== null
                    && array_values((array) ($row->detected_placeholders ?? [])) !== $expectedPlaceholders;

                if (! $row || $row->trashed() || ! Storage::disk('local')->exists($path) || $placeholderMismatch) {
                    $allSynced = false;
                    break;
                }
            }

            if ($allSynced) {
                return;
            }
        }

        $hasActiveTemplate = PptTemplate::query()->where('is_active', true)->exists();

        foreach ($definitions as $filePath => $definition) {
            $row = $existing->get($filePath);
            $fileMissing = ! Storage::disk('local')->exists($filePath);
            $expectedPlaceholders = $definition['variant'] === self::VARIANT_PEDIATRIC_24
                ? self::PEDIATRIC_PLACEHOLDERS
                : null;
            $placeholderMismatch = $expectedPlaceholders !== null
                && $row !== null
                && array_values((array) ($row->detected_placeholders ?? [])) !== $expectedPlaceholders;

            if (! $forceRebuild && $row && ! $row->trashed() && ! $fileMissing && ! $placeholderMismatch) {
                continue;
            }

            $absolutePath = Storage::disk('local')->path($filePath);
            $meta = match ($definition['variant']) {
                self::VARIANT_PEDIATRIC_24 => $this->buildTemplatePediatric24($absolutePath, $hospitalName),
                default => $this->buildTemplateComplete15($absolutePath, $hospitalName),
            };

            if ($row) {
                if ($row->trashed()) {
                    $row->restore();
                }

                if ($forceRebuild) {
                    $row->update([
                        'name' => $definition['name'],
                        'description' => $definition['description'],
                        'hospital_name' => $hospitalName,
                        'file_name' => $definition['file_name'],
                        'file_size' => $meta['file_size'],
                        'slide_count' => $meta['slide_count'],
                        'detected_placeholders' => $meta['detected_placeholders'],
                        'is_active' => $definition['is_default'],
                        'is_default' => $definition['is_default'],
                        'uploaded_by' => $uploadedByUserId ?? $row->uploaded_by,
                    ]);
                } else {
                    $row->update([
                        'file_size' => $meta['file_size'],
                        'slide_count' => $meta['slide_count'],
                        'detected_placeholders' => $meta['detected_placeholders'],
                    ]);
                }

                continue;
            }

            $activateRow = $forceRebuild
                ? $definition['is_default']
                : ($definition['is_default'] && ! $hasActiveTemplate);

            if ($activateRow) {
                $hasActiveTemplate = true;
            }

            PptTemplate::query()->create([
                'name' => $definition['name'],
                'description' => $definition['description'],
                'hospital_name' => $hospitalName,
                'file_name' => $definition['file_name'],
                'file_path' => $filePath,
                'file_size' => $meta['file_size'],
                'slide_count' => $meta['slide_count'],
                'detected_placeholders' => $meta['detected_placeholders'],
                'is_active' => $activateRow,
                'is_default' => $definition['is_default'],
                'uploaded_by' => $uploadedByUserId,
            ]);
        }
    }

    /**
     * @return array<string, array{
     *     variant: string,
     *     name: string,
     *     description: string,
     *     file_name: string,
     *     is_default: bool
     * }>
     */
    protected function officialTemplateDefinitions(): array
    {
        return [
            'ppt_templates/contoh-lengkap-morning-report-15.pptx' => [
                'variant' => self::VARIANT_COMPLETE_15,
                'name' => 'Template 1 — Contoh Lengkap Morning Report (15 Slide)',
                'description' => 'Template 15 slide lengkap: Identitas, Subjektif, Objektif TTV & 4 Regio, Lab Darah, Urinalisa, EKG IGD, CXR IGD, Tabel Masalah, Tabel Assessment & Planning (Dx Utama, Sekunder, Komplikasi), dan Penutup.',
                'file_name' => 'contoh-lengkap-morning-report-15.pptx',
                'is_default' => true,
            ],
            'ppt_templates/morning-report-pediatri-24.pptx' => [
                'variant' => self::VARIANT_PEDIATRIC_24,
                'name' => 'Template 2 — Morning Report Pediatri (24 Slide)',
                'description' => 'Template 24 slide khusus Pediatri: Identitas Anak & Orang Tua, Subjektif 2 slide, Riwayat Imunisasi/Prenatal/Natal/Neonatal/Makan/Tumbuh Kembang, PF IGD & Ruangan, Kurva Pertumbuhan WHO Otomatis (BB/U, PB/U, BB/PB), Lab DL/UL, Radiologis, Daftar Masalah, Assessment, dan Tabel Planning.',
                'file_name' => 'morning-report-pediatri-24.pptx',
                'is_default' => false,
            ],
        ];
    }

    public const PEDIATRIC_PLACEHOLDERS = [
        'pediatric_case_title',
        'patient_name',
        'pediatric_age_dob',
        'gender',
        'patient_address',
        'mother_name',
        'mother_age',
        'mother_education',
        'mother_occupation',
        'father_name',
        'father_age',
        'father_education',
        'father_occupation',
        'chief_complaint',
        'anamnesis_type',
        'hpi_pediatric_1',
        'hpi_pediatric_2',
        'pmh_allergy_pediatric',
        'medications',
        'family_history',
        'hospitalization_surgery_history',
        'immunization_history',
        'prenatal_history',
        'natal_history',
        'neonatal_history',
        'feeding_asi',
        'feeding_sufor',
        'feeding_mpasi',
        'feeding_family',
        'dev_gross_motor',
        'dev_fine_motor',
        'dev_speech',
        'dev_social',
        'social_history',
        'general_condition',
        'gcs',
        'igd_ttv_bullets',
        'exam_head_neck',
        'exam_thorax',
        'exam_abdomen',
        'exam_extremities',
        'ward_name',
        'ward_general_condition',
        'ward_gcs',
        'ward_illness_severity',
        'ward_ttv_bullets',
        'weight_kg',
        'height_cm',
        'head_circumference_cm',
        'muac_cm',
        'ward_exam_head_neck',
        'ward_exam_thorax',
        'ward_exam_abdomen',
        'ward_exam_extremities',
        'ward_exam_genitalia',
        'patient_physical_exam_note',
        'physical_exam_image_note',
        'pediatric_summary_banner',
        'bb_u_range',
        'bb_u_status',
        'pb_u_label',
        'pb_u_range',
        'pb_u_status',
        'bb_pb_label',
        'bb_pb_range',
        'bb_pb_status',
        'lab_blood_impression_numbered',
        'lab_blood_table',
        'lab_urine_impression_1',
        'lab_urine_impression_2',
        'lab_urine_table',
        'urine_collection_method',
        'cxr_findings',
        'cxr_image_note',
        'pediatric_problem_list',
        'diagnosis',
        'secondary_diagnoses',
        'complication_diagnoses',
        'plan_1_no',
        'plan_1_problem',
        'plan_1_diagnostic',
        'plan_1_therapy',
        'plan_1_monitoring',
        'plan_1_education',
        'plan_2_no',
        'plan_2_problem',
        'plan_2_diagnostic',
        'plan_2_therapy',
        'plan_2_monitoring',
        'plan_2_education',
        'plan_3_no',
        'plan_3_problem',
        'plan_3_diagnostic',
        'plan_3_therapy',
        'plan_3_monitoring',
        'plan_3_education',
        'plan_4_no',
        'plan_4_problem',
        'plan_4_diagnostic',
        'plan_4_therapy',
        'plan_4_monitoring',
        'plan_4_education',
    ];

    public const PLACEHOLDERS = [
        'hospital_name',
        'report_title',
        'department',
        'doctor_name',
        'exam_date',
        'exam_date_short',
        'exam_date_day_short',
        'patient_name',
        'mrn',
        'gender',
        'age',
        'patient_address',
        'patient_occupation',
        'anamnesis_type',
        'chief_complaint',
        'hpi',
        'pmh',
        'family_history',
        'medications',
        'allergies',
        'social_history',
        'general_condition',
        'gcs',
        'bp',
        'hr',
        'rr',
        'spo2',
        'temp',
        'exam_head_neck',
        'exam_thorax',
        'exam_abdomen',
        'exam_extremities',
        'lab_blood_table',
        'lab_blood_summary',
        'lab_chemistry_summary',
        'lab_blood_impression',
        'lab_urine_table',
        'lab_urine_summary',
        'lab_urine_impression',
        'ekg_image_note',
        'ekg_findings',
        'cxr_image_note',
        'cxr_findings',
        'problem_id_subjective_1',
        'problem_id_objective_1',
        'temporary_problem_list',
        'permanent_problem_list',
        'problem_id_subjective_2',
        'problem_id_objective_2',
        'temporary_problem_list_2',
        'permanent_problem_list_2',
        'dx_primary_name',
        'dx_primary_pdx',
        'dx_primary_ptx',
        'dx_primary_pmx',
        'dx_primary_edu',
        'dx_secondary_1_name',
        'dx_secondary_1_pdx',
        'dx_secondary_1_ptx',
        'dx_secondary_1_pmx',
        'dx_secondary_1_edu',
        'dx_secondary_2_name',
        'dx_secondary_2_pdx',
        'dx_secondary_2_ptx',
        'dx_secondary_2_pmx',
        'dx_secondary_2_edu',
        'dx_secondary_3_name',
        'dx_secondary_3_pdx',
        'dx_secondary_3_ptx',
        'dx_secondary_3_pmx',
        'dx_secondary_3_edu',
        'dx_complication_name',
        'dx_complication_pdx',
        'dx_complication_ptx',
        'dx_complication_pmx',
        'dx_complication_edu',
    ];

    public function build(
        string $outputPath,
        ?string $hospitalName = null,
        ?string $customLogoPath = null,
        string $variant = self::VARIANT_COMPLETE_15
    ): array {
        return match ($variant) {
            self::VARIANT_STANDARD_12 => $this->buildTemplateStandard12($outputPath, $hospitalName),
            self::VARIANT_PEDIATRIC_24 => $this->buildTemplatePediatric24($outputPath, $hospitalName),
            default => $this->buildTemplateComplete15($outputPath, $hospitalName),
        };
    }

    public function buildTemplatePediatric24(string $outputPath, ?string $hospitalName = null): array
    {
        $hospital = $hospitalName ?: (string) config('ai_soap.hospital.name', 'RSUD Harapan Medika');
        $slides = [
            $this->slidePed1IdentitasPasien(),
            $this->slidePed2SubjektifAnamnesis('1'),
            $this->slidePed2SubjektifAnamnesis('2'),
            $this->slidePed4AnamnesisRpdRpoRpk(),
            $this->slidePed5AnamnesisMrsImunisasi(),
            $this->slidePed6AnamnesisPrenatalNatalNeonatal(),
            $this->slidePed7AnamnesisPemberianMakan(),
            $this->slidePed8AnamnesisTumbuhKembangPsikososial(),
            $this->slidePed9PemeriksaanFisikIgd(),
            $this->slidePed10PemeriksaanFisikRuanganTtvAntropometri(),
            $this->slidePed11PemeriksaanFisikRuanganRegio(),
            $this->slidePed12PemeriksaanFisikRuanganGenitalia(),
            $this->slidePed13WhoChart('who_bb_u_chart', 'BB/U', 'bb_u_range', 'bb_u_status', 'Kurva WHO Weight-for-age (BB/U)'),
            $this->slidePed13WhoChart('who_pb_u_chart', '{{pb_u_label}}', 'pb_u_range', 'pb_u_status', 'Kurva WHO Length/Height-for-age (PB/U)'),
            $this->slidePed13WhoChart('who_bb_pb_chart', '{{bb_pb_label}}', 'bb_pb_range', 'bb_pb_status', 'Kurva WHO Weight-for-length/height (BB/PB)'),
            $this->slidePed16LabDl(),
            $this->slidePed17LabUl('1'),
            $this->slidePed17LabUl('2'),
            $this->slidePed19Radiologis(),
            $this->slidePed20DaftarMasalah(),
            $this->slidePed21Assessment(),
            $this->slidePed22PlanningSingle(1),
            $this->slidePed22PlanningSingle(2),
            $this->slidePed24PlanningDouble(),
        ];

        return $this->writePackage($outputPath, $hospital, $slides, 'Template Morning Report Pediatri (24 Slide)', self::PEDIATRIC_PLACEHOLDERS);
    }

    public function buildTemplateStandard12(string $outputPath, ?string $hospitalName = null): array
    {
        $hospital = $hospitalName ?: (string) config('ai_soap.hospital.name', 'RSUD Harapan Medika');
        $slides = [
            $this->slideIdentitasPasien(),
            $this->slideSubjektifRps(),
            $this->slideSubjektifRiwayat(),
            $this->slideObjektifTtv(),
            $this->slideObjektifFisik2Kolom(),
            $this->slideLabDarah(),
            $this->slideLabUrine(),
            $this->slideProblemTable('1'),
            $this->slideProblemTable('2'),
            $this->slideAssessmentPrimaryAndSecondary1(),
            $this->slideAssessmentSecondary2And3(),
            $this->slideThankYou(),
        ];

        return $this->writePackage($outputPath, $hospital, $slides, 'Template Morning Report 2 (12 Slide)');
    }

    public function buildTemplateComplete15(string $outputPath, ?string $hospitalName = null): array
    {
        $hospital = $hospitalName ?: (string) config('ai_soap.hospital.name', 'RSUD Harapan Medika');
        $slides = [
            $this->slideIdentitasPasien(),
            $this->slideSubjektifRps(),
            $this->slideSubjektifRiwayat(),
            $this->slideObjektifTtv(),
            $this->slideObjektifFisik2Kolom(),
            $this->slideLabDarah(),
            $this->slideLabUrine(),
            $this->slideEkgIgd(),
            $this->slideCxrIgd(),
            $this->slideProblemTable('1'),
            $this->slideProblemTable('2'),
            $this->slideAssessmentPrimaryAndSecondary1(),
            $this->slideAssessmentSecondary2And3(),
            $this->slideAssessmentComplication(),
            $this->slideThankYou(),
        ];

        return $this->writePackage($outputPath, $hospital, $slides, 'Contoh Lengkap Morning Report (15 Slide)');
    }

    protected function writePackage(string $outputPath, string $hospital, array $slides, string $title, ?array $placeholders = null): array
    {
        $dir = dirname($outputPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $zip = new ZipArchive;
        if ($zip->open($outputPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException("Gagal membuat file template PPTX di {$outputPath}");
        }

        $slideCount = count($slides);

        $zip->addFromString('[Content_Types].xml', $this->contentTypesXml($slideCount));
        $zip->addFromString('_rels/.rels', $this->rootRelsXml());
        $zip->addFromString('docProps/app.xml', $this->appPropsXml($slideCount));
        $zip->addFromString('docProps/core.xml', $this->corePropsXml($title.' - '.$hospital));

        $zip->addFromString('ppt/presentation.xml', $this->presentationXml($slideCount));
        $zip->addFromString('ppt/_rels/presentation.xml.rels', $this->presentationRelsXml($slideCount));
        $zip->addFromString('ppt/presProps.xml', $this->presPropsXml());
        $zip->addFromString('ppt/viewProps.xml', $this->viewPropsXml());
        $zip->addFromString('ppt/tableStyles.xml', $this->tableStylesXml());

        $zip->addFromString('ppt/theme/theme1.xml', $this->themeXml());
        $zip->addFromString('ppt/slideMasters/slideMaster1.xml', $this->slideMasterXml());
        $zip->addFromString('ppt/slideMasters/_rels/slideMaster1.xml.rels', $this->slideMasterRelsXml());
        $zip->addFromString('ppt/slideLayouts/slideLayout1.xml', $this->slideLayoutXml());
        $zip->addFromString('ppt/slideLayouts/_rels/slideLayout1.xml.rels', $this->slideLayoutRelsXml());

        foreach ($slides as $index => $slideXml) {
            $slideNumber = $index + 1;
            $zip->addFromString("ppt/slides/slide{$slideNumber}.xml", $slideXml);
            $zip->addFromString("ppt/slides/_rels/slide{$slideNumber}.xml.rels", $this->slideRelsXml());
        }

        $zip->close();

        return [
            'slide_count' => $slideCount,
            'file_size' => filesize($outputPath) ?: 0,
            'detected_placeholders' => $placeholders ?? self::PLACEHOLDERS,
        ];
    }

    protected function slideIdentitasPasien(): string
    {
        $labels = [
            '•   Nama',
            '•   Usia',
            '•   Alamat',
            '•   Pekerjaan',
            '•   RM',
            '•   Tanggal MRS',
            '•   Ruangan',
        ];
        $values = [
            ': {{patient_name}}',
            ': {{age}}',
            ': {{patient_address}}',
            ': {{patient_occupation}}',
            ': {{mrn}}',
            ': {{exam_date}}',
            ': {{department}}',
        ];

        $shapes = $this->textBoxShape(2, 'SlideTitle', 548640, 560000, 10800000, 720000, [
            ['text' => 'Identitas Pasien', 'size' => 3200, 'bold' => false],
        ]);
        $shapes .= $this->textBoxShape(3, 'IdentityLabels', 548640, 1480000, 2900000, 4600000, array_map(
            static fn ($line) => ['text' => $line, 'size' => 2200, 'bold' => false, 'spcAft' => 600],
            $labels
        ));
        $shapes .= $this->textBoxShape(4, 'IdentityValues', 3450000, 1480000, 8200000, 4600000, array_map(
            static fn ($line) => ['text' => $line, 'size' => 2200, 'bold' => false, 'spcAft' => 600],
            $values
        ));

        return $this->wrapSlide($shapes);
    }

    protected function slideSubjektifRps(): string
    {
        $shapes = $this->textBoxShape(2, 'SlideTitle', 548640, 480000, 11100000, 640000, [
            ['text' => 'Subjektif - Riwayat Penyakit Sekarang ({{exam_date_day_short}})', 'size' => 2600, 'bold' => true],
        ]);
        $shapes .= $this->textBoxShape(3, 'RpsBody', 548640, 1250000, 11100000, 5200000, [
            ['text' => '{{anamnesis_type}}', 'size' => 1900, 'bold' => true, 'spcAft' => 350],
            ['text' => 'Keluhan Utama  : {{chief_complaint}}', 'size' => 1900, 'bold' => false, 'spcAft' => 350],
            ['text' => 'Riwayat Penyakit Sekarang :', 'size' => 1900, 'bold' => true, 'spcAft' => 300],
            ['text' => '{{hpi}}', 'size' => 1650, 'bold' => false, 'spcAft' => 350],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slideSubjektifRiwayat(): string
    {
        $shapes = $this->textBoxShape(2, 'HistoryBody', 548640, 950000, 11100000, 5550000, [
            ['text' => 'Riwayat Penyakit Dahulu :', 'size' => 1900, 'bold' => true, 'spcAft' => 80],
            ['text' => '{{pmh}}', 'size' => 1900, 'bold' => false, 'spcAft' => 120],
            ['text' => 'Riwayat Penyakit Keluarga :', 'size' => 1900, 'bold' => true, 'spcAft' => 80],
            ['text' => '{{family_history}}', 'size' => 1900, 'bold' => false, 'spcAft' => 120],
            ['text' => 'Riwayat Pengobatan :', 'size' => 1900, 'bold' => true, 'spcAft' => 80],
            ['text' => '{{medications}}', 'size' => 1900, 'bold' => false, 'spcAft' => 120],
            ['text' => 'Riwayat Alergi : {{allergies}}', 'size' => 1900, 'bold' => false, 'spcAft' => 80],
            ['text' => 'Riwayat Sosial : {{social_history}}', 'size' => 1900, 'bold' => false, 'spcAft' => 0],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slideObjektifTtv(): string
    {
        $shapes = $this->textBoxShape(2, 'SlideTitle', 548640, 480000, 11100000, 640000, [
            ['text' => 'Objektif - Pemeriksaan Fisik IGD ({{exam_date_day_short}})', 'size' => 2600, 'bold' => true],
        ]);
        $shapes .= $this->textBoxShape(3, 'TtvLabels', 548640, 1450000, 2900000, 4600000, [
            ['text' => '•   Keadaan Umum', 'size' => 2000, 'bold' => true, 'spcAft' => 350],
            ['text' => '•   GCS', 'size' => 2000, 'bold' => true, 'spcAft' => 700],
            ['text' => 'TTV', 'size' => 2000, 'bold' => true, 'spcBef' => 200, 'spcAft' => 300],
            ['text' => '•   TD', 'size' => 1900, 'bold' => false, 'spcAft' => 280],
            ['text' => '•   Nadi', 'size' => 1900, 'bold' => false, 'spcAft' => 280],
            ['text' => '•   RR', 'size' => 1900, 'bold' => false, 'spcAft' => 280],
            ['text' => '•   SpO2', 'size' => 1900, 'bold' => false, 'spcAft' => 280],
            ['text' => '•   Suhu', 'size' => 1900, 'bold' => false, 'spcAft' => 280],
        ]);
        $shapes .= $this->textBoxShape(4, 'TtvValues', 3450000, 1450000, 8200000, 4600000, [
            ['text' => ': {{general_condition}}', 'size' => 2000, 'bold' => false, 'spcAft' => 350],
            ['text' => ': {{gcs}}', 'size' => 2000, 'bold' => false, 'spcAft' => 700],
            ['text' => ' ', 'size' => 2000, 'bold' => false, 'spcBef' => 200, 'spcAft' => 300],
            ['text' => ': {{bp}} mmHg', 'size' => 1900, 'bold' => false, 'spcAft' => 280],
            ['text' => ': {{hr}} x/menit', 'size' => 1900, 'bold' => false, 'spcAft' => 280],
            ['text' => ': {{rr}} x/menit', 'size' => 1900, 'bold' => false, 'spcAft' => 280],
            ['text' => ': {{spo2}} %', 'size' => 1900, 'bold' => false, 'spcAft' => 280],
            ['text' => ': {{temp}} °C', 'size' => 1900, 'bold' => false, 'spcAft' => 280],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slideObjektifFisik2Kolom(): string
    {
        $shapes = $this->textBoxShape(2, 'LeftColumn', 480000, 1050000, 5500000, 5400000, [
            ['text' => 'Kepala / Leher', 'size' => 1650, 'bold' => true, 'spcAft' => 180],
            ['text' => '{{exam_head_neck}}', 'size' => 1400, 'bold' => false, 'spcAft' => 450],
            ['text' => 'Thorax', 'size' => 1650, 'bold' => true, 'spcAft' => 180],
            ['text' => '{{exam_thorax}}', 'size' => 1400, 'bold' => false, 'spcAft' => 250],
        ]);
        $shapes .= $this->textBoxShape(3, 'RightColumn', 6200000, 1050000, 5500000, 5400000, [
            ['text' => 'Abdomen', 'size' => 1650, 'bold' => true, 'spcAft' => 180],
            ['text' => '{{exam_abdomen}}', 'size' => 1400, 'bold' => false, 'spcAft' => 450],
            ['text' => 'Ekstremitas', 'size' => 1650, 'bold' => true, 'spcAft' => 180],
            ['text' => '{{exam_extremities}}', 'size' => 1400, 'bold' => false, 'spcAft' => 250],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slideLabDarah(): string
    {
        $shapes = $this->textBoxShape(2, 'SlideTitle', 500000, 500000, 11100000, 680000, [
            ['text' => 'Pemeriksaan Lab ({{exam_date_short}})', 'size' => 3000, 'bold' => true],
        ]);
        $shapes .= $this->borderedSlotShape(3, 'ImageSlot_lab_blood_image', 548640, 1480000, 6000000, 4650000, [
            ['text' => '{{lab_blood_table}}', 'size' => 1300, 'bold' => false],
        ]);
        $shapes .= $this->textBoxShape(4, 'LabBloodNotes', 7000000, 1180000, 4650000, 5200000, [
            ['text' => 'Darah Lengkap:', 'size' => 1350, 'bold' => false, 'spcAft' => 60],
            ['text' => '{{lab_blood_summary}}', 'size' => 1350, 'bold' => false, 'spcAft' => 100, 'marL' => 457200, 'indent' => -228600, 'bullet' => '-'],
            ['text' => 'Kimia Darah', 'size' => 1350, 'bold' => false, 'spcAft' => 60],
            ['text' => '{{lab_chemistry_summary}}', 'size' => 1350, 'bold' => false, 'spcAft' => 380, 'marL' => 457200, 'indent' => -228600, 'bullet' => '-'],
            ['text' => 'Kesan:', 'size' => 1350, 'bold' => false, 'spcAft' => 80],
            ['text' => '{{lab_blood_impression}}', 'size' => 1350, 'bold' => false, 'spcAft' => 120, 'align' => 'just', 'marL' => 457200, 'indent' => -228600, 'bullet' => '-'],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slideLabUrine(): string
    {
        $shapes = $this->textBoxShape(2, 'SlideTitle', 548640, 420000, 11100000, 680000, [
            ['text' => 'Pemeriksaan Lab ({{exam_date_short}})', 'size' => 2800, 'bold' => true],
        ]);
        $shapes .= $this->borderedSlotShape(3, 'ImageSlot_lab_urine_image', 548640, 1220000, 6450000, 4800000, [
            ['text' => '{{lab_urine_table}}', 'size' => 1300, 'bold' => false],
        ]);
        $shapes .= $this->textBoxShape(4, 'LabUrineNotes', 7250000, 1220000, 4450000, 4900000, [
            ['text' => 'Urinalisa:', 'size' => 1500, 'bold' => false, 'spcAft' => 200],
            ['text' => '{{lab_urine_summary}}', 'size' => 1350, 'bold' => false, 'spcAft' => 550],
            ['text' => 'Kesan:', 'size' => 1500, 'bold' => false, 'spcAft' => 200],
            ['text' => '{{lab_urine_impression}}', 'size' => 1350, 'bold' => false, 'spcAft' => 300],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slideEkgIgd(): string
    {
        $shapes = $this->textBoxShape(2, 'SlideTitle', 548640, 420000, 11100000, 680000, [
            ['text' => 'Pemeriksaan EKG IGD ({{exam_date_short}})', 'size' => 2800, 'bold' => true],
        ]);
        $shapes .= $this->borderedSlotShape(3, 'ImageSlot_ekg_image', 548640, 1220000, 6450000, 4800000, [
            ['text' => '{{ekg_image_note}}', 'size' => 1400, 'bold' => false],
        ]);
        $shapes .= $this->textBoxShape(4, 'EkgFindings', 7250000, 1220000, 4450000, 4900000, [
            ['text' => '{{ekg_findings}}', 'size' => 1400, 'bold' => false, 'spcAft' => 300],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slideCxrIgd(): string
    {
        $shapes = $this->textBoxShape(2, 'SlideTitle', 548640, 420000, 11100000, 680000, [
            ['text' => 'Pemeriksaan CXR IGD ({{exam_date_short}})', 'size' => 2800, 'bold' => true],
        ]);
        $shapes .= $this->borderedSlotShape(3, 'ImageSlot_cxr_image', 900000, 1220000, 5800000, 5000000, [
            ['text' => '{{cxr_image_note}}', 'size' => 1400, 'bold' => false],
        ]);
        $shapes .= $this->textBoxShape(4, 'CxrFindings', 7050000, 1220000, 4650000, 5000000, [
            ['text' => '{{cxr_findings}}', 'size' => 1450, 'bold' => false, 'spcAft' => 300],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slideProblemTable(string $part): string
    {
        $suffix = $part === '1' ? '1' : '2';
        $tempTag = $part === '1' ? '{{temporary_problem_list}}' : '{{temporary_problem_list_2}}';
        $permTag = $part === '1' ? '{{permanent_problem_list}}' : '{{permanent_problem_list_2}}';

        $cols = [2680000, 3320000, 2750000, 3202000];
        $rowsXml = '';
        $border = 'BFBFBF';

        // Row 1: Identifikasi Masalah (span 2) | Daftar Masalah (span 2)
        $rowsXml .= $this->tableRow(440000, [
            $this->tableCell('Identifikasi Masalah', ['bold' => true, 'size' => 1350, 'align' => 'ctr', 'anchor' => 'ctr', 'borderColor' => $border, 'gridSpan' => 2]),
            $this->tableCell('', ['hMerge' => true, 'borderColor' => $border]),
            $this->tableCell('Daftar Masalah', ['bold' => true, 'size' => 1350, 'align' => 'ctr', 'anchor' => 'ctr', 'borderColor' => $border, 'gridSpan' => 2]),
            $this->tableCell('', ['hMerge' => true, 'borderColor' => $border]),
        ]);

        // Row 2: Subjektif | Objektif | Temporary Problem List | Permanent Problem List
        $rowsXml .= $this->tableRow(460000, [
            $this->tableCell('Subjektif', ['bold' => true, 'size' => 1300, 'align' => 'ctr', 'anchor' => 'ctr', 'borderColor' => $border]),
            $this->tableCell('Objektif', ['bold' => true, 'size' => 1300, 'align' => 'ctr', 'anchor' => 'ctr', 'borderColor' => $border]),
            $this->tableCell('Temporary Problem List', ['bold' => true, 'italic' => true, 'size' => 1300, 'align' => 'ctr', 'anchor' => 'ctr', 'borderColor' => $border]),
            $this->tableCell('Permanent Problem List', ['bold' => true, 'italic' => true, 'size' => 1300, 'align' => 'ctr', 'anchor' => 'ctr', 'borderColor' => $border]),
        ]);

        // Row 3: Content row
        $rowsXml .= $this->tableRow(5838000, [
            $this->tableCell("{{problem_id_subjective_{$suffix}}}", ['size' => 1150, 'borderColor' => $border]),
            $this->tableCell("{{problem_id_objective_{$suffix}}}", ['size' => 1150, 'borderColor' => $border]),
            $this->tableCell($tempTag, ['size' => 1150, 'borderColor' => $border]),
            $this->tableCell($permTag, ['size' => 1150, 'borderColor' => $border]),
        ]);

        $tbl = $this->tableGraphicFrame(2, 'ProblemTable_'.$suffix, 120000, 60000, 11952000, 6738000, $cols, $rowsXml);

        return $this->wrapSlide($tbl);
    }

    protected function slideAssessmentPrimaryAndSecondary1(): string
    {
        $cols = [1950000, 2450000, 2450000, 2450000, 2450000];
        $rowsXml = '';

        // Row 1: Assessment | Planning (span 4)
        $rowsXml .= $this->tableRow(520000, [
            $this->tableCell('Assessment', ['bold' => true, 'size' => 1400, 'align' => 'ctr', 'anchor' => 'ctr']),
            $this->tableCell('Planning', ['bold' => true, 'size' => 1400, 'align' => 'ctr', 'anchor' => 'ctr', 'gridSpan' => 4]),
            $this->tableCell('', ['hMerge' => true]),
            $this->tableCell('', ['hMerge' => true]),
            $this->tableCell('', ['hMerge' => true]),
        ]);

        // Row 2: Dx Utama : (rowSpan 3) | Pdx | Ptx | Pmx | Edukasi
        $rowsXml .= $this->tableRow(460000, [
            $this->tableCell('Dx Utama :', ['bold' => true, 'size' => 1350, 'rowSpan' => 3]),
            $this->tableCell('Diagnosis (Pdx)', ['bold' => true, 'size' => 1300, 'align' => 'ctr', 'anchor' => 'ctr']),
            $this->tableCell('Terapi (Ptx)', ['bold' => true, 'size' => 1300, 'align' => 'ctr', 'anchor' => 'ctr']),
            $this->tableCell('Monitoring (Pmx)', ['bold' => true, 'size' => 1300, 'align' => 'ctr', 'anchor' => 'ctr']),
            $this->tableCell('Edukasi', ['bold' => true, 'size' => 1300, 'align' => 'ctr', 'anchor' => 'ctr']),
        ]);

        // Row 3: Dx Utama Name (#D9D9D9 banner, span 4)
        $rowsXml .= $this->tableRow(420000, [
            $this->tableCell('', ['vMerge' => true]),
            $this->tableCell('{{dx_primary_name}}', ['bold' => false, 'size' => 1250, 'align' => 'ctr', 'anchor' => 'ctr', 'fill' => 'D9D9D9', 'gridSpan' => 4]),
            $this->tableCell('', ['hMerge' => true, 'fill' => 'D9D9D9']),
            $this->tableCell('', ['hMerge' => true, 'fill' => 'D9D9D9']),
            $this->tableCell('', ['hMerge' => true, 'fill' => 'D9D9D9']),
        ]);

        // Row 4: Dx Utama Details
        $rowsXml .= $this->tableRow(2100000, [
            $this->tableCell('', ['vMerge' => true]),
            $this->tableCell('{{dx_primary_pdx}}', ['size' => 1150]),
            $this->tableCell('{{dx_primary_ptx}}', ['size' => 1150]),
            $this->tableCell('{{dx_primary_pmx}}', ['size' => 1150]),
            $this->tableCell('{{dx_primary_edu}}', ['size' => 1150]),
        ]);

        // Row 5: Dx Sekunder: (rowSpan 2) | Dx Sekunder 1 Name (#D9D9D9 banner, span 4)
        $rowsXml .= $this->tableRow(420000, [
            $this->tableCell('Dx Sekunder:', ['bold' => true, 'size' => 1350, 'rowSpan' => 2]),
            $this->tableCell('{{dx_secondary_1_name}}', ['bold' => false, 'size' => 1250, 'align' => 'ctr', 'anchor' => 'ctr', 'fill' => 'D9D9D9', 'gridSpan' => 4]),
            $this->tableCell('', ['hMerge' => true, 'fill' => 'D9D9D9']),
            $this->tableCell('', ['hMerge' => true, 'fill' => 'D9D9D9']),
            $this->tableCell('', ['hMerge' => true, 'fill' => 'D9D9D9']),
        ]);

        // Row 6: Dx Sekunder 1 Details
        $rowsXml .= $this->tableRow(2100000, [
            $this->tableCell('', ['vMerge' => true]),
            $this->tableCell('{{dx_secondary_1_pdx}}', ['size' => 1150]),
            $this->tableCell('{{dx_secondary_1_ptx}}', ['size' => 1150]),
            $this->tableCell('{{dx_secondary_1_pmx}}', ['size' => 1150]),
            $this->tableCell('{{dx_secondary_1_edu}}', ['size' => 1150]),
        ]);

        $tbl = $this->tableGraphicFrame(2, 'AssessmentTable1', 220000, 240000, 11750000, 6020000, $cols, $rowsXml);

        return $this->wrapSlide($tbl);
    }

    protected function slideAssessmentSecondary2And3(): string
    {
        $cols = [1950000, 2450000, 2450000, 2450000, 2450000];
        $rowsXml = '';

        $rowsXml .= $this->tableRow(520000, [
            $this->tableCell('Assessment', ['bold' => true, 'size' => 1400, 'align' => 'ctr', 'anchor' => 'ctr']),
            $this->tableCell('Planning', ['bold' => true, 'size' => 1400, 'align' => 'ctr', 'anchor' => 'ctr', 'gridSpan' => 4]),
            $this->tableCell('', ['hMerge' => true]),
            $this->tableCell('', ['hMerge' => true]),
            $this->tableCell('', ['hMerge' => true]),
        ]);

        $rowsXml .= $this->tableRow(460000, [
            $this->tableCell('Dx Sekunder :', ['bold' => true, 'size' => 1350, 'rowSpan' => 5]),
            $this->tableCell('Diagnosis (Pdx)', ['bold' => true, 'size' => 1300, 'align' => 'ctr', 'anchor' => 'ctr']),
            $this->tableCell('Terapi (Ptx)', ['bold' => true, 'size' => 1300, 'align' => 'ctr', 'anchor' => 'ctr']),
            $this->tableCell('Monitoring (Pmx)', ['bold' => true, 'size' => 1300, 'align' => 'ctr', 'anchor' => 'ctr']),
            $this->tableCell('Edukasi', ['bold' => true, 'size' => 1300, 'align' => 'ctr', 'anchor' => 'ctr']),
        ]);

        $rowsXml .= $this->tableRow(420000, [
            $this->tableCell('', ['vMerge' => true]),
            $this->tableCell('{{dx_secondary_2_name}}', ['bold' => false, 'size' => 1250, 'align' => 'ctr', 'anchor' => 'ctr', 'fill' => 'D9D9D9', 'gridSpan' => 4]),
            $this->tableCell('', ['hMerge' => true, 'fill' => 'D9D9D9']),
            $this->tableCell('', ['hMerge' => true, 'fill' => 'D9D9D9']),
            $this->tableCell('', ['hMerge' => true, 'fill' => 'D9D9D9']),
        ]);

        $rowsXml .= $this->tableRow(1850000, [
            $this->tableCell('', ['vMerge' => true]),
            $this->tableCell('{{dx_secondary_2_pdx}}', ['size' => 1150]),
            $this->tableCell('{{dx_secondary_2_ptx}}', ['size' => 1150]),
            $this->tableCell('{{dx_secondary_2_pmx}}', ['size' => 1150]),
            $this->tableCell('{{dx_secondary_2_edu}}', ['size' => 1150]),
        ]);

        $rowsXml .= $this->tableRow(420000, [
            $this->tableCell('', ['vMerge' => true]),
            $this->tableCell('{{dx_secondary_3_name}}', ['bold' => false, 'size' => 1250, 'align' => 'ctr', 'anchor' => 'ctr', 'fill' => 'D9D9D9', 'gridSpan' => 4]),
            $this->tableCell('', ['hMerge' => true, 'fill' => 'D9D9D9']),
            $this->tableCell('', ['hMerge' => true, 'fill' => 'D9D9D9']),
            $this->tableCell('', ['hMerge' => true, 'fill' => 'D9D9D9']),
        ]);

        $rowsXml .= $this->tableRow(1850000, [
            $this->tableCell('', ['vMerge' => true]),
            $this->tableCell('{{dx_secondary_3_pdx}}', ['size' => 1150]),
            $this->tableCell('{{dx_secondary_3_ptx}}', ['size' => 1150]),
            $this->tableCell('{{dx_secondary_3_pmx}}', ['size' => 1150]),
            $this->tableCell('{{dx_secondary_3_edu}}', ['size' => 1150]),
        ]);

        $tbl = $this->tableGraphicFrame(2, 'AssessmentTable2', 220000, 240000, 11750000, 5520000, $cols, $rowsXml);

        return $this->wrapSlide($tbl);
    }

    protected function slideAssessmentComplication(): string
    {
        $cols = [1950000, 2450000, 2450000, 2450000, 2450000];
        $rowsXml = '';

        $rowsXml .= $this->tableRow(520000, [
            $this->tableCell('Assessment', ['bold' => true, 'size' => 1400, 'align' => 'ctr', 'anchor' => 'ctr']),
            $this->tableCell('Planning', ['bold' => true, 'size' => 1400, 'align' => 'ctr', 'anchor' => 'ctr', 'gridSpan' => 4]),
            $this->tableCell('', ['hMerge' => true]),
            $this->tableCell('', ['hMerge' => true]),
            $this->tableCell('', ['hMerge' => true]),
        ]);

        $rowsXml .= $this->tableRow(460000, [
            $this->tableCell('Dx Komplikasi :', ['bold' => true, 'size' => 1350, 'rowSpan' => 3]),
            $this->tableCell('Diagnosis (Pdx)', ['bold' => true, 'size' => 1300, 'align' => 'ctr', 'anchor' => 'ctr']),
            $this->tableCell('Terapi (Ptx)', ['bold' => true, 'size' => 1300, 'align' => 'ctr', 'anchor' => 'ctr']),
            $this->tableCell('Monitoring (Pmx)', ['bold' => true, 'size' => 1300, 'align' => 'ctr', 'anchor' => 'ctr']),
            $this->tableCell('Edukasi', ['bold' => true, 'size' => 1300, 'align' => 'ctr', 'anchor' => 'ctr']),
        ]);

        $rowsXml .= $this->tableRow(420000, [
            $this->tableCell('', ['vMerge' => true]),
            $this->tableCell('{{dx_complication_name}}', ['bold' => false, 'size' => 1250, 'align' => 'ctr', 'anchor' => 'ctr', 'fill' => 'D9D9D9', 'gridSpan' => 4]),
            $this->tableCell('', ['hMerge' => true, 'fill' => 'D9D9D9']),
            $this->tableCell('', ['hMerge' => true, 'fill' => 'D9D9D9']),
            $this->tableCell('', ['hMerge' => true, 'fill' => 'D9D9D9']),
        ]);

        $rowsXml .= $this->tableRow(2400000, [
            $this->tableCell('', ['vMerge' => true]),
            $this->tableCell('{{dx_complication_pdx}}', ['size' => 1150]),
            $this->tableCell('{{dx_complication_ptx}}', ['size' => 1150]),
            $this->tableCell('{{dx_complication_pmx}}', ['size' => 1150]),
            $this->tableCell('{{dx_complication_edu}}', ['size' => 1150]),
        ]);

        $tbl = $this->tableGraphicFrame(2, 'AssessmentTable3', 220000, 480000, 11750000, 3800000, $cols, $rowsXml);

        return $this->wrapSlide($tbl);
    }

    protected function slideThankYou(): string
    {
        $shape = $this->textBoxShape(2, 'ThankYou', 1500000, 2700000, 9192000, 1200000, [
            ['text' => 'Terima Kasih', 'size' => 3600, 'bold' => true, 'align' => 'ctr'],
        ]);

        return $this->wrapSlide($shape);
    }

    protected function slidePed1IdentitasPasien(): string
    {
        $font = 'Times New Roman';
        $shapes = $this->styledShape(2, 'CaseBanner', 396000, 320000, 11400000, 560000, [
            ['text' => '{{pediatric_case_title}}', 'size' => 2600, 'bold' => false, 'font' => $font],
        ], ['fill' => 'FFA726', 'anchor' => 'ctr']);

        $shapes .= $this->textBoxShape(3, 'SectionTitle', 396000, 1020000, 11000000, 460000, [
            ['text' => 'Identitas Pasien', 'size' => 2000, 'bold' => false, 'font' => $font],
        ]);

        $shapes .= $this->textBoxShape(4, 'PatientLabels', 620000, 1520000, 2600000, 2100000, [
            ['text' => 'Nama', 'size' => 1800, 'font' => $font, 'bullet' => '●', 'marL' => 342900, 'indent' => -228600, 'spcAft' => 180],
            ['text' => 'Usia / Tgl. Lahir', 'size' => 1800, 'font' => $font, 'bullet' => '●', 'marL' => 342900, 'indent' => -228600, 'spcAft' => 180],
            ['text' => 'Jenis Kelamin', 'size' => 1800, 'font' => $font, 'bullet' => '●', 'marL' => 342900, 'indent' => -228600, 'spcAft' => 180],
            ['text' => 'Alamat', 'size' => 1800, 'font' => $font, 'bullet' => '●', 'marL' => 342900, 'indent' => -228600, 'spcAft' => 0],
        ]);

        $shapes .= $this->textBoxShape(5, 'PatientValues', 3250000, 1520000, 8400000, 2100000, [
            ['text' => ': {{patient_name}}', 'size' => 1800, 'font' => $font, 'spcAft' => 180],
            ['text' => ': {{pediatric_age_dob}}', 'size' => 1800, 'font' => $font, 'spcAft' => 180],
            ['text' => ': {{gender}}', 'size' => 1800, 'font' => $font, 'spcAft' => 180],
            ['text' => ': {{patient_address}}', 'size' => 1800, 'font' => $font, 'spcAft' => 0],
        ]);

        $shapes .= $this->textBoxShape(6, 'MotherHeader', 396000, 4120000, 4800000, 420000, [
            ['text' => 'Ibu', 'size' => 1700, 'font' => $font],
        ]);
        $shapes .= $this->textBoxShape(7, 'MotherLabels', 620000, 4580000, 1750000, 1800000, [
            ['text' => 'Nama', 'size' => 1650, 'font' => $font, 'bullet' => '●', 'marL' => 342900, 'indent' => -228600, 'spcAft' => 140],
            ['text' => 'Usia', 'size' => 1650, 'font' => $font, 'bullet' => '●', 'marL' => 342900, 'indent' => -228600, 'spcAft' => 140],
            ['text' => 'Pendidikan', 'size' => 1650, 'font' => $font, 'bullet' => '●', 'marL' => 342900, 'indent' => -228600, 'spcAft' => 140],
            ['text' => 'Pekerjaan', 'size' => 1650, 'font' => $font, 'bullet' => '●', 'marL' => 342900, 'indent' => -228600, 'spcAft' => 0],
        ]);
        $shapes .= $this->textBoxShape(8, 'MotherValues', 2400000, 4580000, 3200000, 1800000, [
            ['text' => ': {{mother_name}}', 'size' => 1650, 'font' => $font, 'spcAft' => 140],
            ['text' => ': {{mother_age}}', 'size' => 1650, 'font' => $font, 'spcAft' => 140],
            ['text' => ': {{mother_education}}', 'size' => 1650, 'font' => $font, 'spcAft' => 140],
            ['text' => ': {{mother_occupation}}', 'size' => 1650, 'font' => $font, 'spcAft' => 0],
        ]);

        $shapes .= $this->textBoxShape(9, 'FatherHeader', 5750000, 4120000, 4800000, 420000, [
            ['text' => 'Ayah', 'size' => 1700, 'font' => $font],
        ]);
        $shapes .= $this->textBoxShape(10, 'FatherLabels', 5980000, 4580000, 1750000, 1800000, [
            ['text' => 'Nama', 'size' => 1650, 'font' => $font, 'bullet' => '●', 'marL' => 342900, 'indent' => -228600, 'spcAft' => 140],
            ['text' => 'Usia', 'size' => 1650, 'font' => $font, 'bullet' => '●', 'marL' => 342900, 'indent' => -228600, 'spcAft' => 140],
            ['text' => 'Pendidikan', 'size' => 1650, 'font' => $font, 'bullet' => '●', 'marL' => 342900, 'indent' => -228600, 'spcAft' => 140],
            ['text' => 'Pekerjaan', 'size' => 1650, 'font' => $font, 'bullet' => '●', 'marL' => 342900, 'indent' => -228600, 'spcAft' => 0],
        ]);
        $shapes .= $this->textBoxShape(11, 'FatherValues', 7760000, 4580000, 3900000, 1800000, [
            ['text' => ': {{father_name}}', 'size' => 1650, 'font' => $font, 'spcAft' => 140],
            ['text' => ': {{father_age}}', 'size' => 1650, 'font' => $font, 'spcAft' => 140],
            ['text' => ': {{father_education}}', 'size' => 1650, 'font' => $font, 'spcAft' => 140],
            ['text' => ': {{father_occupation}}', 'size' => 1650, 'font' => $font, 'spcAft' => 0],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slidePed2SubjektifAnamnesis(string $part): string
    {
        $font = 'Times New Roman';

        if ($part === '1') {
            $shapes = $this->textBoxShape(2, 'SlideTitle', 400000, 260000, 11392000, 560000, [
                ['text' => 'Subjektif - Anamnesis', 'size' => 2600, 'bold' => true, 'align' => 'ctr', 'font' => $font],
            ]);
            $shapes .= $this->textBoxShape(3, 'AnamnesisHeader', 396000, 940000, 11400000, 820000, [
                ['text' => 'Keluhan Utama: {{chief_complaint}}', 'size' => 1550, 'bold' => true, 'font' => $font, 'spcAft' => 180],
                ['text' => 'Riwayat Penyakit Sekarang ({{anamnesis_type}}):', 'size' => 1550, 'bold' => true, 'font' => $font, 'spcAft' => 0],
            ]);
            $shapes .= $this->textBoxShape(4, 'HpiBody', 396000, 1800000, 11400000, 4720000, [
                ['text' => '{{hpi_pediatric_1}}', 'size' => 1450, 'font' => $font, 'spcAft' => 180],
            ]);

            return $this->wrapSlide($shapes);
        }

        $shapes = $this->textBoxShape(2, 'SlideTitle', 400000, 260000, 11392000, 560000, [
            ['text' => 'Subjektif - Anamnesis (Lanjutan)', 'size' => 2600, 'bold' => true, 'align' => 'ctr', 'font' => $font],
        ]);
        $shapes .= $this->textBoxShape(3, 'AnamnesisHeader', 396000, 940000, 11400000, 440000, [
            ['text' => 'Riwayat Penyakit Sekarang (Lanjutan):', 'size' => 1550, 'bold' => true, 'font' => $font, 'spcAft' => 0],
        ]);
        $shapes .= $this->textBoxShape(4, 'HpiBody', 396000, 1420000, 11400000, 5100000, [
            ['text' => '{{hpi_pediatric_2}}', 'size' => 1450, 'font' => $font, 'spcAft' => 180],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slidePed4AnamnesisRpdRpoRpk(): string
    {
        $font = 'Times New Roman';
        $shapes = $this->textBoxShape(2, 'SlideTitle', 400000, 260000, 11392000, 560000, [
            ['text' => 'ANAMNESIS', 'size' => 2600, 'bold' => true, 'align' => 'ctr', 'font' => $font],
        ]);
        $shapes .= $this->textBoxShape(3, 'Body', 460000, 960000, 11260000, 5500000, [
            ['text' => 'Riwayat Penyakit Dahulu/Alergi:', 'size' => 1600, 'bold' => true, 'font' => $font, 'spcAft' => 160],
            ['text' => '{{pmh_allergy_pediatric}}', 'size' => 1500, 'font' => $font, 'spcAft' => 380],
            ['text' => 'Riwayat Pengobatan:', 'size' => 1600, 'bold' => true, 'font' => $font, 'spcAft' => 160],
            ['text' => '{{medications}}', 'size' => 1500, 'font' => $font, 'spcAft' => 380],
            ['text' => 'Riwayat Penyakit Keluarga:', 'size' => 1600, 'bold' => true, 'font' => $font, 'spcAft' => 160],
            ['text' => '{{family_history}}', 'size' => 1500, 'font' => $font, 'spcAft' => 0],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slidePed5AnamnesisMrsImunisasi(): string
    {
        $font = 'Times New Roman';
        $shapes = $this->textBoxShape(2, 'SlideTitle', 400000, 260000, 11392000, 560000, [
            ['text' => 'ANAMNESIS', 'size' => 2600, 'bold' => true, 'align' => 'ctr', 'font' => $font],
        ]);
        $shapes .= $this->textBoxShape(3, 'Body', 460000, 960000, 11260000, 5500000, [
            ['text' => 'Riwayat MRS/Operasi:', 'size' => 1600, 'bold' => true, 'font' => $font, 'spcAft' => 180],
            ['text' => '{{hospitalization_surgery_history}}', 'size' => 1500, 'font' => $font, 'spcAft' => 450],
            ['text' => 'Riwayat Imunisasi:', 'size' => 1600, 'bold' => true, 'font' => $font, 'spcAft' => 180],
            ['text' => '{{immunization_history}}', 'size' => 1500, 'font' => $font, 'spcAft' => 0],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slidePed6AnamnesisPrenatalNatalNeonatal(): string
    {
        $font = 'Times New Roman';
        $shapes = $this->textBoxShape(2, 'SlideTitle', 400000, 260000, 11392000, 560000, [
            ['text' => 'ANAMNESIS', 'size' => 2600, 'bold' => true, 'align' => 'ctr', 'font' => $font],
        ]);
        $shapes .= $this->textBoxShape(3, 'Body', 460000, 960000, 11260000, 5500000, [
            ['text' => 'Riwayat Prenatal:', 'size' => 1600, 'bold' => true, 'font' => $font, 'spcAft' => 140],
            ['text' => '{{prenatal_history}}', 'size' => 1500, 'font' => $font, 'spcAft' => 420],
            ['text' => 'Riwayat Natal:', 'size' => 1600, 'bold' => true, 'font' => $font, 'spcAft' => 140],
            ['text' => '{{natal_history}}', 'size' => 1500, 'font' => $font, 'spcAft' => 420],
            ['text' => 'Riwayat Neonatal:', 'size' => 1600, 'bold' => true, 'font' => $font, 'spcAft' => 140],
            ['text' => '{{neonatal_history}}', 'size' => 1500, 'font' => $font, 'spcAft' => 0],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slidePed7AnamnesisPemberianMakan(): string
    {
        $font = 'Times New Roman';
        $shapes = $this->textBoxShape(2, 'SlideTitle', 400000, 260000, 11392000, 560000, [
            ['text' => 'ANAMNESIS', 'size' => 2600, 'bold' => true, 'align' => 'ctr', 'font' => $font],
        ]);
        $shapes .= $this->textBoxShape(3, 'Body', 460000, 960000, 11260000, 5500000, [
            ['text' => 'Riwayat Pemberian Makan:', 'size' => 1600, 'bold' => true, 'font' => $font, 'spcAft' => 220],
            ['text' => 'ASI: {{feeding_asi}}', 'size' => 1500, 'font' => $font, 'bullet' => '●', 'marL' => 457200, 'indent' => -228600, 'spcAft' => 240],
            ['text' => 'Susu Formula (SUFOR): {{feeding_sufor}}', 'size' => 1500, 'font' => $font, 'bullet' => '●', 'marL' => 457200, 'indent' => -228600, 'spcAft' => 240],
            ['text' => 'MPASI: {{feeding_mpasi}}', 'size' => 1500, 'font' => $font, 'bullet' => '●', 'marL' => 457200, 'indent' => -228600, 'spcAft' => 240],
            ['text' => 'Makanan keluarga: {{feeding_family}}', 'size' => 1500, 'font' => $font, 'bullet' => '●', 'marL' => 457200, 'indent' => -228600, 'spcAft' => 0],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slidePed8AnamnesisTumbuhKembangPsikososial(): string
    {
        $font = 'Times New Roman';
        $shapes = $this->textBoxShape(2, 'SlideTitle', 400000, 260000, 11392000, 560000, [
            ['text' => 'ANAMNESIS', 'size' => 2600, 'bold' => true, 'align' => 'ctr', 'font' => $font],
        ]);
        $shapes .= $this->textBoxShape(3, 'Body', 460000, 940000, 11260000, 5600000, [
            ['text' => 'Riwayat Tumbuh Kembang:', 'size' => 1550, 'bold' => true, 'font' => $font, 'spcAft' => 160],
            ['text' => 'Motorik kasar: {{dev_gross_motor}}', 'size' => 1450, 'font' => $font, 'bullet' => '●', 'marL' => 457200, 'indent' => -228600, 'spcAft' => 110],
            ['text' => 'Motorik halus: {{dev_fine_motor}}', 'size' => 1450, 'font' => $font, 'bullet' => '●', 'marL' => 457200, 'indent' => -228600, 'spcAft' => 110],
            ['text' => 'Kemampuan berbicara: {{dev_speech}}', 'size' => 1450, 'font' => $font, 'bullet' => '●', 'marL' => 457200, 'indent' => -228600, 'spcAft' => 110],
            ['text' => 'Kemampuan sosial: {{dev_social}}', 'size' => 1450, 'font' => $font, 'bullet' => '●', 'marL' => 457200, 'indent' => -228600, 'spcAft' => 300],
            ['text' => 'Riwayat Psikososial:', 'size' => 1550, 'bold' => true, 'font' => $font, 'spcAft' => 160],
            ['text' => '{{social_history}}', 'size' => 1450, 'font' => $font, 'spcAft' => 0],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slidePed9PemeriksaanFisikIgd(): string
    {
        $font = 'Times New Roman';
        $shapes = $this->textBoxShape(2, 'SlideTitle', 460000, 260000, 11260000, 560000, [
            ['text' => 'Pemeriksaan Fisik - IGD', 'size' => 2600, 'bold' => true, 'font' => $font],
        ]);
        $shapes .= $this->textBoxShape(3, 'LeftColumn', 460000, 960000, 5400000, 5500000, [
            ['text' => 'Keadaan Umum', 'size' => 1350, 'bold' => true, 'font' => $font, 'spcAft' => 100],
            ['text' => 'Keadaan Umum : {{general_condition}}', 'size' => 1350, 'font' => $font, 'spcAft' => 80],
            ['text' => 'Kesadaran : {{gcs}}', 'size' => 1350, 'font' => $font, 'spcAft' => 260],
            ['text' => 'TTV', 'size' => 1350, 'bold' => true, 'font' => $font, 'spcAft' => 100],
            ['text' => '{{igd_ttv_bullets}}', 'size' => 1350, 'font' => $font, 'spcAft' => 260],
            ['text' => 'Kepala/Leher', 'size' => 1350, 'bold' => true, 'font' => $font, 'spcAft' => 100],
            ['text' => '{{exam_head_neck}}', 'size' => 1350, 'font' => $font, 'spcAft' => 0],
        ]);
        $shapes .= $this->textBoxShape(4, 'RightColumn', 6100000, 960000, 5620000, 5500000, [
            ['text' => 'Thorax', 'size' => 1350, 'bold' => true, 'italic' => true, 'font' => $font, 'spcAft' => 80],
            ['text' => '{{exam_thorax}}', 'size' => 1300, 'font' => $font, 'spcAft' => 200],
            ['text' => 'Abdomen', 'size' => 1350, 'bold' => true, 'font' => $font, 'spcAft' => 80],
            ['text' => '{{exam_abdomen}}', 'size' => 1300, 'font' => $font, 'spcAft' => 200],
            ['text' => 'Ekstremitas', 'size' => 1350, 'bold' => true, 'font' => $font, 'spcAft' => 80],
            ['text' => '{{exam_extremities}}', 'size' => 1300, 'font' => $font, 'spcAft' => 0],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slidePed10PemeriksaanFisikRuanganTtvAntropometri(): string
    {
        $font = 'Times New Roman';
        $shapes = $this->textBoxShape(2, 'SlideTitle', 500000, 320000, 11200000, 560000, [
            ['text' => 'Pemeriksaan Fisik - {{ward_name}}', 'size' => 2600, 'bold' => true, 'font' => $font],
        ]);
        $shapes .= $this->textBoxShape(3, 'LeftColumn', 500000, 1080000, 7400000, 5200000, [
            ['text' => 'Keadaan Umum', 'size' => 1600, 'bold' => true, 'font' => $font, 'spcAft' => 180],
            ['text' => 'Keadaan Umum : {{ward_general_condition}}', 'size' => 1600, 'font' => $font, 'spcAft' => 140],
            ['text' => 'Kesadaran : {{ward_gcs}}', 'size' => 1600, 'font' => $font, 'spcAft' => 140],
            ['text' => 'Keadaan Sakit : {{ward_illness_severity}}', 'size' => 1600, 'font' => $font, 'spcAft' => 420],
            ['text' => 'TTV', 'size' => 1600, 'bold' => true, 'font' => $font, 'spcAft' => 180],
            ['text' => '{{ward_ttv_bullets}}', 'size' => 1550, 'font' => $font, 'spcAft' => 0],
        ]);
        $shapes .= $this->textBoxShape(4, 'RightColumn', 8350000, 1080000, 3400000, 3600000, [
            ['text' => 'Antropometri', 'size' => 1600, 'bold' => true, 'font' => $font, 'spcAft' => 200],
            ['text' => 'BB : {{weight_kg}} kg', 'size' => 1600, 'font' => $font, 'bullet' => '●', 'marL' => 420000, 'indent' => -210000, 'spcAft' => 180],
            ['text' => 'PB : {{height_cm}} cm', 'size' => 1600, 'font' => $font, 'bullet' => '●', 'marL' => 420000, 'indent' => -210000, 'spcAft' => 180],
            ['text' => 'LK : {{head_circumference_cm}} cm', 'size' => 1600, 'font' => $font, 'bullet' => '●', 'marL' => 420000, 'indent' => -210000, 'spcAft' => 180],
            ['text' => 'LILA : {{muac_cm}} cm', 'size' => 1600, 'font' => $font, 'bullet' => '●', 'marL' => 420000, 'indent' => -210000, 'spcAft' => 0],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slidePed11PemeriksaanFisikRuanganRegio(): string
    {
        $font = 'Times New Roman';
        $shapes = $this->textBoxShape(2, 'SlideTitle', 500000, 320000, 11200000, 560000, [
            ['text' => 'Pemeriksaan Fisik - {{ward_name}}', 'size' => 2600, 'bold' => true, 'font' => $font],
        ]);
        $shapes .= $this->textBoxShape(3, 'LeftColumn', 500000, 980000, 6200000, 5500000, [
            ['text' => 'Kepala/Leher', 'size' => 1350, 'bold' => true, 'font' => $font, 'spcAft' => 80],
            ['text' => '{{ward_exam_head_neck}}', 'size' => 1250, 'font' => $font, 'spcAft' => 180],
            ['text' => 'Thorax', 'size' => 1350, 'bold' => true, 'italic' => true, 'font' => $font, 'spcAft' => 80],
            ['text' => '{{ward_exam_thorax}}', 'size' => 1250, 'font' => $font, 'spcAft' => 0],
        ]);
        $shapes .= $this->textBoxShape(4, 'RightColumn', 7100000, 980000, 4650000, 5500000, [
            ['text' => 'Abdomen', 'size' => 1350, 'bold' => true, 'font' => $font, 'spcAft' => 80],
            ['text' => '{{ward_exam_abdomen}}', 'size' => 1250, 'font' => $font, 'spcAft' => 220],
            ['text' => 'Ekstremitas', 'size' => 1350, 'bold' => true, 'font' => $font, 'spcAft' => 80],
            ['text' => '{{ward_exam_extremities}}', 'size' => 1250, 'font' => $font, 'spcAft' => 220],
            ['text' => 'Genitalia', 'size' => 1350, 'bold' => true, 'font' => $font, 'spcAft' => 80],
            ['text' => '{{ward_exam_genitalia}}', 'size' => 1250, 'font' => $font, 'spcAft' => 0],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slidePed12PemeriksaanFisikRuanganGenitalia(): string
    {
        $font = 'Times New Roman';
        $shapes = $this->textBoxShape(2, 'SlideTitle', 500000, 320000, 11200000, 560000, [
            ['text' => 'Pemeriksaan Fisik - {{ward_name}}', 'size' => 2600, 'bold' => true, 'font' => $font],
        ]);
        $shapes .= $this->textBoxShape(3, 'Body', 500000, 1080000, 4600000, 5000000, [
            ['text' => 'Pemeriksaan Fisik Pasien', 'size' => 1500, 'bold' => true, 'font' => $font, 'spcAft' => 200],
            ['text' => '{{patient_physical_exam_note}}', 'size' => 1450, 'font' => $font, 'align' => 'just', 'spcAft' => 0],
        ]);
        $shapes .= $this->borderedSlotShape(4, 'ImageSlot_physical_exam_image', 5400000, 1080000, 6250000, 5000000, [
            ['text' => '{{physical_exam_image_note}}', 'size' => 1400, 'font' => $font, 'align' => 'ctr'],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slidePed13WhoChart(
        string $slotName,
        string $metricLabel,
        string $rangeTag,
        string $statusTag,
        string $placeholderNote
    ): string {
        $font = 'Times New Roman';
        $shapes = $this->styledShape(2, 'PatientBanner', 1560000, 460000, 9072000, 600000, [
            ['text' => '{{pediatric_summary_banner}}', 'size' => 2000, 'bold' => false, 'align' => 'ctr', 'font' => $font],
        ], ['fill' => 'A4C2F4', 'anchor' => 'ctr']);

        $shapes .= $this->borderedSlotShape(3, 'ImageSlot_'.$slotName, 420000, 1550000, 7000000, 4800000, [
            ['text' => $placeholderNote, 'size' => 1500, 'align' => 'ctr', 'font' => $font],
        ]);

        $shapes .= $this->styledShape(4, 'WhoResult', 7620000, 2750000, 4250000, 1750000, [
            ['text' => "{$metricLabel} : {{{$rangeTag}}}", 'size' => 2200, 'bold' => false, 'align' => 'ctr', 'font' => $font, 'spcAft' => 280],
            ['text' => "{{{$statusTag}}}", 'size' => 2200, 'bold' => false, 'align' => 'ctr', 'font' => $font, 'spcAft' => 0],
        ], ['anchor' => 'ctr']);

        return $this->wrapSlide($shapes);
    }

    protected function slidePed16LabDl(): string
    {
        $font = 'Times New Roman';
        $shapes = $this->textBoxShape(2, 'SlideTitle', 400000, 260000, 11392000, 560000, [
            ['text' => 'HASIL LABORATORIUM - DL', 'size' => 2600, 'bold' => true, 'align' => 'ctr', 'font' => $font],
        ]);
        $shapes .= $this->textBoxShape(3, 'LabNotes', 380000, 1080000, 4250000, 5400000, [
            ['text' => '{{lab_blood_impression_numbered}}', 'size' => 1350, 'font' => $font, 'spcAft' => 140],
        ]);
        $shapes .= $this->borderedSlotShape(4, 'ImageSlot_lab_blood_image', 4780000, 1450000, 7050000, 4500000, [
            ['text' => '{{lab_blood_table}}', 'size' => 1250, 'font' => $font],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slidePed17LabUl(string $part): string
    {
        $font = 'Times New Roman';
        $slot = $part === '1' ? 'ImageSlot_lab_urine_image' : 'ImageSlot_lab_urine_image_2';
        $impTag = $part === '1' ? '{{lab_urine_impression_1}}' : '{{lab_urine_impression_2}}';

        $shapes = $this->textBoxShape(2, 'SlideTitle', 400000, 260000, 11392000, 560000, [
            ['text' => "HASIL LABORATORIUM - UL ({$part})", 'size' => 2600, 'bold' => true, 'align' => 'ctr', 'font' => $font],
        ]);
        $shapes .= $this->textBoxShape(3, 'LabUrineNotes', 380000, 1020000, 4350000, 5500000, [
            ['text' => $impTag, 'size' => 1300, 'font' => $font, 'spcAft' => 120],
        ]);
        $shapes .= $this->borderedSlotShape(4, $slot, 4900000, 1150000, 6900000, 4500000, [
            ['text' => '{{lab_urine_table}}', 'size' => 1250, 'font' => $font],
        ]);
        $shapes .= $this->textBoxShape(5, 'UrineMethod', 4900000, 5820000, 6900000, 500000, [
            ['text' => 'Metode pengambilan spesimen urine: {{urine_collection_method}}', 'size' => 1400, 'font' => $font, 'align' => 'ctr'],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slidePed19Radiologis(): string
    {
        $font = 'Times New Roman';
        $shapes = $this->textBoxShape(2, 'SlideTitle', 400000, 260000, 11392000, 560000, [
            ['text' => 'HASIL RADIOLOGIS', 'size' => 2600, 'bold' => true, 'align' => 'ctr', 'font' => $font],
        ]);
        $shapes .= $this->textBoxShape(3, 'CxrFindings', 420000, 1150000, 5650000, 5200000, [
            ['text' => '{{cxr_findings}}', 'size' => 1500, 'font' => $font, 'spcAft' => 140],
        ]);
        $shapes .= $this->borderedSlotShape(4, 'ImageSlot_cxr_image', 6350000, 1150000, 5350000, 4900000, [
            ['text' => '{{cxr_image_note}}', 'size' => 1400, 'font' => $font, 'align' => 'ctr'],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slidePed20DaftarMasalah(): string
    {
        $font = 'Times New Roman';
        $shapes = $this->textBoxShape(2, 'SlideTitle', 400000, 260000, 11392000, 560000, [
            ['text' => 'DAFTAR MASALAH', 'size' => 2600, 'bold' => true, 'align' => 'ctr', 'font' => $font],
        ]);
        $shapes .= $this->textBoxShape(3, 'ProblemBody', 560000, 1200000, 11050000, 5100000, [
            ['text' => '{{pediatric_problem_list}}', 'size' => 1650, 'font' => $font, 'spcAft' => 180],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slidePed21Assessment(): string
    {
        $font = 'Times New Roman';
        $shapes = $this->textBoxShape(2, 'SlideTitle', 400000, 260000, 11392000, 560000, [
            ['text' => 'ASSESSMENT', 'size' => 2600, 'bold' => true, 'italic' => true, 'align' => 'ctr', 'font' => $font],
        ]);
        $shapes .= $this->textBoxShape(3, 'AssessmentLabelPrimary', 560000, 1300000, 3500000, 1100000, [
            ['text' => 'Diagnosis Utama', 'size' => 1850, 'font' => $font, 'bullet' => '●', 'marL' => 457200, 'indent' => -228600, 'spcAft' => 0],
        ]);
        $shapes .= $this->textBoxShape(4, 'AssessmentValuePrimary', 4150000, 1300000, 7450000, 1100000, [
            ['text' => ': {{diagnosis}}', 'size' => 1850, 'font' => $font, 'spcAft' => 0],
        ]);
        $shapes .= $this->textBoxShape(5, 'AssessmentLabelSecondary', 560000, 2600000, 3500000, 1400000, [
            ['text' => 'Diagnosis Penyerta', 'size' => 1850, 'font' => $font, 'bullet' => '●', 'marL' => 457200, 'indent' => -228600, 'spcAft' => 0],
        ]);
        $shapes .= $this->textBoxShape(6, 'AssessmentValueSecondary', 4150000, 2600000, 7450000, 1400000, [
            ['text' => ': {{secondary_diagnoses}}', 'size' => 1850, 'font' => $font, 'spcAft' => 0],
        ]);
        $shapes .= $this->textBoxShape(7, 'AssessmentLabelComplication', 560000, 4200000, 3500000, 1400000, [
            ['text' => 'Diagnosis Komplikasi', 'size' => 1850, 'font' => $font, 'bullet' => '●', 'marL' => 457200, 'indent' => -228600, 'spcAft' => 0],
        ]);
        $shapes .= $this->textBoxShape(8, 'AssessmentValueComplication', 4150000, 4200000, 7450000, 1400000, [
            ['text' => ': {{complication_diagnoses}}', 'size' => 1850, 'font' => $font, 'spcAft' => 0],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slidePed22PlanningSingle(int $num): string
    {
        $font = 'Times New Roman';
        $title = $this->textBoxShape(2, 'SlideTitle', 400000, 180000, 11392000, 520000, [
            ['text' => 'PLANNING', 'size' => 2400, 'bold' => true, 'italic' => true, 'align' => 'ctr', 'font' => $font],
        ]);

        $cols = [520000, 1450000, 1300000, 3100000, 2731000, 2731000];
        $rowsXml = $this->pediatricPlanningHeaderRows($font);
        $rowsXml .= $this->tableRow(4700000, [
            $this->tableCell("{{plan_{$num}_no}}", ['size' => 1200, 'font' => $font]),
            $this->tableCell("{{plan_{$num}_problem}}", ['size' => 1200, 'font' => $font]),
            $this->tableCell("{{plan_{$num}_diagnostic}}", ['size' => 1150, 'font' => $font]),
            $this->tableCell("{{plan_{$num}_therapy}}", ['size' => 1150, 'font' => $font]),
            $this->tableCell("{{plan_{$num}_monitoring}}", ['size' => 1150, 'font' => $font]),
            $this->tableCell("{{plan_{$num}_education}}", ['size' => 1150, 'font' => $font]),
        ]);

        $tbl = $this->tableGraphicFrame(3, 'PlanningTable_'.$num, 180000, 780000, 11832000, 5580000, $cols, $rowsXml);

        return $this->wrapSlide($title.$tbl);
    }

    protected function slidePed24PlanningDouble(): string
    {
        $font = 'Times New Roman';
        $title = $this->textBoxShape(2, 'SlideTitle', 400000, 180000, 11392000, 520000, [
            ['text' => 'PLANNING', 'size' => 2400, 'bold' => true, 'italic' => true, 'align' => 'ctr', 'font' => $font],
        ]);

        $cols = [520000, 1450000, 1300000, 3100000, 2731000, 2731000];
        $rowsXml = $this->pediatricPlanningHeaderRows($font);
        $rowsXml .= $this->tableRow(2700000, [
            $this->tableCell('{{plan_3_no}}', ['size' => 1150, 'font' => $font]),
            $this->tableCell('{{plan_3_problem}}', ['size' => 1150, 'font' => $font]),
            $this->tableCell('{{plan_3_diagnostic}}', ['size' => 1100, 'font' => $font]),
            $this->tableCell('{{plan_3_therapy}}', ['size' => 1100, 'font' => $font]),
            $this->tableCell('{{plan_3_monitoring}}', ['size' => 1100, 'font' => $font]),
            $this->tableCell('{{plan_3_education}}', ['size' => 1100, 'font' => $font]),
        ]);
        $rowsXml .= $this->tableRow(2000000, [
            $this->tableCell('{{plan_4_no}}', ['size' => 1150, 'font' => $font]),
            $this->tableCell('{{plan_4_problem}}', ['size' => 1150, 'font' => $font]),
            $this->tableCell('{{plan_4_diagnostic}}', ['size' => 1100, 'font' => $font]),
            $this->tableCell('{{plan_4_therapy}}', ['size' => 1100, 'font' => $font]),
            $this->tableCell('{{plan_4_monitoring}}', ['size' => 1100, 'font' => $font]),
            $this->tableCell('{{plan_4_education}}', ['size' => 1100, 'font' => $font]),
        ]);

        $tbl = $this->tableGraphicFrame(3, 'PlanningTable_3_4', 180000, 780000, 11832000, 5580000, $cols, $rowsXml);

        return $this->wrapSlide($title.$tbl);
    }

    protected function pediatricPlanningHeaderRows(string $font): string
    {
        $rows = $this->tableRow(440000, [
            $this->tableCell('No', ['bold' => true, 'size' => 1250, 'align' => 'ctr', 'anchor' => 'ctr', 'rowSpan' => 2, 'font' => $font]),
            $this->tableCell('Problem', ['bold' => true, 'italic' => true, 'size' => 1250, 'align' => 'ctr', 'anchor' => 'ctr', 'rowSpan' => 2, 'font' => $font]),
            $this->tableCell('Planning', ['bold' => true, 'italic' => true, 'size' => 1250, 'align' => 'ctr', 'anchor' => 'ctr', 'gridSpan' => 4, 'font' => $font]),
            $this->tableCell('', ['hMerge' => true]),
            $this->tableCell('', ['hMerge' => true]),
            $this->tableCell('', ['hMerge' => true]),
        ]);

        $rows .= $this->tableRow(440000, [
            $this->tableCell('', ['vMerge' => true]),
            $this->tableCell('', ['vMerge' => true]),
            $this->tableCell('Diagnostic', ['bold' => true, 'italic' => true, 'size' => 1200, 'align' => 'ctr', 'anchor' => 'ctr', 'font' => $font]),
            $this->tableCell('Terapi', ['bold' => true, 'size' => 1200, 'align' => 'ctr', 'anchor' => 'ctr', 'font' => $font]),
            $this->tableCell('Monitoring', ['bold' => true, 'italic' => true, 'size' => 1200, 'align' => 'ctr', 'anchor' => 'ctr', 'font' => $font]),
            $this->tableCell('Edukasi', ['bold' => true, 'size' => 1200, 'align' => 'ctr', 'anchor' => 'ctr', 'font' => $font]),
        ]);

        return $rows;
    }

    protected function wrapSlide(string $innerShapesXml): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">'
            .'<p:cSld>'
            .'<p:bg><p:bgPr><a:solidFill><a:srgbClr val="FFFFFF"/></a:solidFill><a:effectLst/></p:bgPr></p:bg>'
            .'<p:spTree>'
            .'<p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>'
            .'<p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/><a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr>'
            .$innerShapesXml
            .'</p:spTree>'
            .'</p:cSld>'
            .'<p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr>'
            .'</p:sld>';
    }

    protected function textBoxShape(int $id, string $name, int $x, int $y, int $cx, int $cy, array $paragraphs): string
    {
        return $this->buildShape($id, $name, $x, $y, $cx, $cy, $paragraphs, false);
    }

    protected function borderedSlotShape(int $id, string $name, int $x, int $y, int $cx, int $cy, array $paragraphs): string
    {
        return $this->buildShape($id, $name, $x, $y, $cx, $cy, $paragraphs, true);
    }

    protected function styledShape(int $id, string $name, int $x, int $y, int $cx, int $cy, array $paragraphs, array $opts = []): string
    {
        return $this->buildShape($id, $name, $x, $y, $cx, $cy, $paragraphs, false, $opts);
    }

    protected function buildShape(int $id, string $name, int $x, int $y, int $cx, int $cy, array $paragraphs, bool $withBorder, array $opts = []): string
    {
        $escName = htmlspecialchars($name, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        if (! empty($opts['fill'])) {
            $fillClr = htmlspecialchars((string) $opts['fill'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $fillAndBorder = "<a:solidFill><a:srgbClr val=\"{$fillClr}\"/></a:solidFill>";
        } elseif ($withBorder) {
            $fillAndBorder = '<a:solidFill><a:srgbClr val="F8FAFC"/></a:solidFill><a:ln w="9525"><a:solidFill><a:srgbClr val="CBD5E1"/></a:solidFill></a:ln>';
        } else {
            $fillAndBorder = '<a:noFill/>';
        }

        $pXml = '';
        foreach ($paragraphs as $p) {
            $txt = htmlspecialchars((string) $p['text'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $sz = (int) ($p['size'] ?? 1500);
            $b = ! empty($p['bold']) ? ' b="1"' : '';
            $it = ! empty($p['italic']) ? ' i="1"' : '';
            $font = htmlspecialchars((string) ($p['font'] ?? 'Arial'), ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $pPrAttrs = '';
            if (isset($p['marL'])) {
                $pPrAttrs .= ' marL="'.(int) $p['marL'].'"';
            }
            if (isset($p['indent'])) {
                $pPrAttrs .= ' indent="'.(int) $p['indent'].'"';
            }
            if (! empty($p['align'])) {
                $pPrAttrs .= ' algn="'.$p['align'].'"';
            }
            $spcBef = isset($p['spcBef']) ? '<a:spcBef><a:spcPts val="'.(int) $p['spcBef'].'"/></a:spcBef>' : '';
            $spcAft = isset($p['spcAft']) ? '<a:spcAft><a:spcPts val="'.(int) $p['spcAft'].'"/></a:spcAft>' : '';
            $bulletXml = '';
            if (! empty($p['bullet'])) {
                $buChar = htmlspecialchars((string) $p['bullet'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $bulletXml = "<a:buFont typeface=\"{$font}\"/><a:buChar char=\"{$buChar}\"/>";
            }
            $pXml .= "<a:p><a:pPr{$pPrAttrs}>{$spcBef}{$spcAft}{$bulletXml}</a:pPr><a:r><a:rPr lang=\"id-ID\" sz=\"{$sz}\"{$b}{$it}><a:solidFill><a:srgbClr val=\"000000\"/></a:solidFill><a:latin typeface=\"{$font}\"/></a:rPr><a:t xml:space=\"preserve\">{$txt}</a:t></a:r></a:p>";
        }

        $anchorAttr = ! empty($opts['anchor']) ? ' anchor="'.htmlspecialchars((string) $opts['anchor'], ENT_XML1 | ENT_QUOTES, 'UTF-8').'"' : '';

        return '<p:sp>'
            ."<p:nvSpPr><p:cNvPr id=\"{$id}\" name=\"{$escName}\"/><p:cNvSpPr txBox=\"1\"/><p:nvPr/></p:nvSpPr>"
            ."<p:spPr><a:xfrm><a:off x=\"{$x}\" y=\"{$y}\"/><a:ext cx=\"{$cx}\" cy=\"{$cy}\"/></a:xfrm>"
            ."<a:prstGeom prst=\"rect\"><a:avLst/></a:prstGeom>{$fillAndBorder}</p:spPr>"
            ."<p:txBody><a:bodyPr wrap=\"square\"{$anchorAttr} lIns=\"91440\" tIns=\"68580\" rIns=\"91440\" bIns=\"68580\"><a:normAutofit fontScale=\"85000\" lnSpcReduction=\"10000\"/></a:bodyPr><a:lstStyle/>{$pXml}</p:txBody>"
            .'</p:sp>';
    }

    protected function tableGraphicFrame(int $id, string $name, int $x, int $y, int $cx, int $cy, array $colWidths, string $rowsXml): string
    {
        $escName = htmlspecialchars($name, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $gridCols = '';
        foreach ($colWidths as $w) {
            $gridCols .= "<a:gridCol w=\"{$w}\"/>";
        }

        return '<p:graphicFrame>'
            ."<p:nvGraphicFramePr><p:cNvPr id=\"{$id}\" name=\"{$escName}\"/><p:cNvGraphicFramePr><a:graphicFrameLocks noGrp=\"1\"/></p:cNvGraphicFramePr><p:nvPr/></p:nvGraphicFramePr>"
            ."<p:xfrm><a:off x=\"{$x}\" y=\"{$y}\"/><a:ext cx=\"{$cx}\" cy=\"{$cy}\"/></p:xfrm>"
            .'<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/table">'
            ."<a:tbl><a:tblPr/><a:tblGrid>{$gridCols}</a:tblGrid>{$rowsXml}</a:tbl>"
            .'</a:graphicData></a:graphic>'
            .'</p:graphicFrame>';
    }

    protected function tableRow(int $height, array $cellsXml): string
    {
        return "<a:tr h=\"{$height}\">".implode('', $cellsXml).'</a:tr>';
    }

    protected function tableCell(string $text, array $opts = []): string
    {
        $attrs = '';
        if (! empty($opts['gridSpan'])) {
            $attrs .= ' gridSpan="'.(int) $opts['gridSpan'].'"';
        }
        if (! empty($opts['rowSpan'])) {
            $attrs .= ' rowSpan="'.(int) $opts['rowSpan'].'"';
        }
        if (! empty($opts['hMerge'])) {
            $attrs .= ' hMerge="1"';
        }
        if (! empty($opts['vMerge'])) {
            $attrs .= ' vMerge="1"';
        }

        $sz = (int) ($opts['size'] ?? 1200);
        $b = ! empty($opts['bold']) ? ' b="1"' : '';
        $i = ! empty($opts['italic']) ? ' i="1"' : '';
        $algn = ! empty($opts['align']) ? ' algn="'.$opts['align'].'"' : '';
        $anchor = $opts['anchor'] ?? 't';
        $fill = $opts['fill'] ?? 'FFFFFF';
        $borderColor = $opts['borderColor'] ?? '000000';
        $font = htmlspecialchars((string) ($opts['font'] ?? 'Arial'), ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $escText = htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $borders = "<a:lnL w=\"6350\"><a:solidFill><a:srgbClr val=\"{$borderColor}\"/></a:solidFill></a:lnL>"
            ."<a:lnR w=\"6350\"><a:solidFill><a:srgbClr val=\"{$borderColor}\"/></a:solidFill></a:lnR>"
            ."<a:lnT w=\"6350\"><a:solidFill><a:srgbClr val=\"{$borderColor}\"/></a:solidFill></a:lnT>"
            ."<a:lnB w=\"6350\"><a:solidFill><a:srgbClr val=\"{$borderColor}\"/></a:solidFill></a:lnB>";

        return "<a:tc{$attrs}>"
            .'<a:txBody><a:bodyPr wrap="square"/><a:lstStyle/>'
            ."<a:p><a:pPr{$algn}/><a:r><a:rPr lang=\"id-ID\" sz=\"{$sz}\"{$b}{$i}><a:solidFill><a:srgbClr val=\"000000\"/></a:solidFill><a:latin typeface=\"{$font}\"/></a:rPr><a:t xml:space=\"preserve\">{$escText}</a:t></a:r></a:p>"
            .'</a:txBody>'
            ."<a:tcPr marL=\"100000\" marR=\"100000\" marT=\"75000\" marB=\"75000\" anchor=\"{$anchor}\">{$borders}<a:solidFill><a:srgbClr val=\"{$fill}\"/></a:solidFill></a:tcPr>"
            .'</a:tc>';
    }

    protected function contentTypesXml(int $slideCount): string
    {
        $slideOverrides = '';
        for ($i = 1; $i <= $slideCount; $i++) {
            $slideOverrides .= "<Override PartName=\"/ppt/slides/slide{$i}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.presentationml.slide+xml\"/>";
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Default Extension="png" ContentType="image/png"/>'
            .'<Default Extension="jpg" ContentType="image/jpeg"/>'
            .'<Default Extension="jpeg" ContentType="image/jpeg"/>'
            .'<Override PartName="/ppt/presentation.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml"/>'
            .'<Override PartName="/ppt/slideMasters/slideMaster1.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slideMaster+xml"/>'
            .'<Override PartName="/ppt/slideLayouts/slideLayout1.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slideLayout+xml"/>'
            .'<Override PartName="/ppt/theme/theme1.xml" ContentType="application/vnd.openxmlformats-officedocument.theme+xml"/>'
            .'<Override PartName="/ppt/presProps.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.presProps+xml"/>'
            .'<Override PartName="/ppt/viewProps.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.viewProps+xml"/>'
            .'<Override PartName="/ppt/tableStyles.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.tableStyles+xml"/>'
            .'<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            .'<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            .$slideOverrides
            .'</Types>';
    }

    protected function rootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="ppt/presentation.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            .'<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            .'</Relationships>';
    }

    protected function presentationXml(int $slideCount): string
    {
        $sldIds = '';
        for ($i = 1; $i <= $slideCount; $i++) {
            $id = 255 + $i;
            $rId = 'rId'.($i + 1);
            $sldIds .= "<p:sldId id=\"{$id}\" r:id=\"{$rId}\"/>";
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<p:presentation xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">'
            .'<p:sldMasterIdLst><p:sldMasterId id="2147483648" r:id="rId1"/></p:sldMasterIdLst>'
            .'<p:sldIdLst>'.$sldIds.'</p:sldIdLst>'
            .'<p:sldSz cx="12192000" cy="6858000"/>'
            .'<p:notesSz cx="6858000" cy="9144000"/>'
            .'</p:presentation>';
    }

    protected function presentationRelsXml(int $slideCount): string
    {
        $rels = '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideMaster" Target="slideMasters/slideMaster1.xml"/>';
        $nextId = 2;

        for ($i = 1; $i <= $slideCount; $i++) {
            $rels .= "<Relationship Id=\"rId{$nextId}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide\" Target=\"slides/slide{$i}.xml\"/>";
            $nextId++;
        }

        $rels .= "<Relationship Id=\"rId{$nextId}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/presProps\" Target=\"presProps.xml\"/>";
        $nextId++;
        $rels .= "<Relationship Id=\"rId{$nextId}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/viewProps\" Target=\"viewProps.xml\"/>";
        $nextId++;
        $rels .= "<Relationship Id=\"rId{$nextId}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/theme\" Target=\"theme/theme1.xml\"/>";
        $nextId++;
        $rels .= "<Relationship Id=\"rId{$nextId}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/tableStyles\" Target=\"tableStyles.xml\"/>";

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .$rels
            .'</Relationships>';
    }

    protected function slideRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideLayout" Target="../slideLayouts/slideLayout1.xml"/>'
            .'</Relationships>';
    }

    protected function slideMasterXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<p:sldMaster xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">'
            .'<p:cSld><p:bg><p:bgRef idx="1001"><a:schemeClr val="bg1"/></p:bgRef></p:bg>'
            .'<p:spTree><p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>'
            .'<p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/><a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr>'
            .'</p:spTree></p:cSld>'
            .'<p:clrMap bg1="lt1" tx1="dk1" bg2="lt2" tx2="dk2" accent1="accent1" accent2="accent2" accent3="accent3" accent4="accent4" accent5="accent5" accent6="accent6" hlink="hlink" folHlink="folHlink"/>'
            .'<p:sldLayoutIdLst><p:sldLayoutId id="2147483649" r:id="rId1"/></p:sldLayoutIdLst>'
            .'</p:sldMaster>';
    }

    protected function slideMasterRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideLayout" Target="../slideLayouts/slideLayout1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/theme" Target="../theme/theme1.xml"/>'
            .'</Relationships>';
    }

    protected function slideLayoutXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<p:sldLayout xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" type="blank" preserve="1">'
            .'<p:cSld name="Morning Report Clean">'
            .'<p:spTree><p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>'
            .'<p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/><a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr>'
            .'</p:spTree></p:cSld><p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr></p:sldLayout>';
    }

    protected function slideLayoutRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideMaster" Target="../slideMasters/slideMaster1.xml"/>'
            .'</Relationships>';
    }

    protected function themeXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<a:theme xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" name="Morning Report Academic">'
            .'<a:themeElements>'
            .'<a:clrScheme name="Clinical">'
            .'<a:dk1><a:srgbClr val="000000"/></a:dk1>'
            .'<a:lt1><a:srgbClr val="FFFFFF"/></a:lt1>'
            .'<a:dk2><a:srgbClr val="1E293B"/></a:dk2>'
            .'<a:lt2><a:srgbClr val="F8FAFC"/></a:lt2>'
            .'<a:accent1><a:srgbClr val="2563EB"/></a:accent1>'
            .'<a:accent2><a:srgbClr val="0EA5E9"/></a:accent2>'
            .'<a:accent3><a:srgbClr val="10B981"/></a:accent3>'
            .'<a:accent4><a:srgbClr val="F59E0B"/></a:accent4>'
            .'<a:accent5><a:srgbClr val="6366F1"/></a:accent5>'
            .'<a:accent6><a:srgbClr val="D9D9D9"/></a:accent6>'
            .'<a:hlink><a:srgbClr val="2563EB"/></a:hlink>'
            .'<a:folHlink><a:srgbClr val="1D4ED8"/></a:folHlink>'
            .'</a:clrScheme>'
            .'<a:fontScheme name="Arial">'
            .'<a:majorFont><a:latin typeface="Arial"/><a:ea typeface=""/><a:cs typeface=""/></a:majorFont>'
            .'<a:minorFont><a:latin typeface="Arial"/><a:ea typeface=""/><a:cs typeface=""/></a:minorFont>'
            .'</a:fontScheme>'
            .'<a:fmtScheme name="Clean">'
            .'<a:fillStyleLst><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:fillStyleLst>'
            .'<a:lnStyleLst><a:ln w="9525"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln><a:ln w="19050"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln><a:ln w="25400"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln></a:lnStyleLst>'
            .'<a:effectStyleLst><a:effectStyle><a:effectLst/></a:effectStyle><a:effectStyle><a:effectLst/></a:effectStyle><a:effectStyle><a:effectLst/></a:effectStyle></a:effectStyleLst>'
            .'<a:bgFillStyleLst><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:bgFillStyleLst>'
            .'</a:fmtScheme>'
            .'</a:themeElements></a:theme>';
    }

    protected function presPropsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<p:presProps xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"/>';
    }

    protected function viewPropsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<p:viewProps xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"/>';
    }

    protected function tableStylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<a:tblStyleLst xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" def="{5C22544A-7EE6-4342-B048-85BDC9FD1C3A}"/>';
    }

    protected function corePropsXml(string $title): string
    {
        $t = htmlspecialchars($title, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            ."<dc:title>{$t}</dc:title>"
            .'<dc:creator>AI SOAP Generator</dc:creator>'
            .'</cp:coreProperties>';
    }

    protected function appPropsXml(int $slideCount): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties">'
            .'<Application>AI SOAP Generator</Application>'
            ."<Slides>{$slideCount}</Slides>"
            .'</Properties>';
    }
}
