<?php

namespace App\Services;

use ZipArchive;

class DefaultPptTemplateBuilder
{
    public const VARIANT_STANDARD_12 = 'standard12';
    public const VARIANT_COMPLETE_15 = 'complete15';

    public const PLACEHOLDERS = [
        'hospital_name',
        'report_title',
        'department',
        'doctor_name',
        'exam_date',
        'exam_date_short',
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
        return $variant === self::VARIANT_STANDARD_12
            ? $this->buildTemplateStandard12($outputPath, $hospitalName)
            : $this->buildTemplateComplete15($outputPath, $hospitalName);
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

    protected function writePackage(string $outputPath, string $hospital, array $slides, string $title): array
    {
        $dir = dirname($outputPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $zip = new ZipArchive();
        if ($zip->open($outputPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException("Gagal membuat file template PPTX di {$outputPath}");
        }

        $slideCount = count($slides);

        $zip->addFromString('[Content_Types].xml', $this->contentTypesXml($slideCount));
        $zip->addFromString('_rels/.rels', $this->rootRelsXml());
        $zip->addFromString('docProps/app.xml', $this->appPropsXml($slideCount));
        $zip->addFromString('docProps/core.xml', $this->corePropsXml($title . ' - ' . $hospital));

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
            'detected_placeholders' => self::PLACEHOLDERS,
        ];
    }

    protected function slideIdentitasPasien(): string
    {
        $rows = [
            '•   Nama            : {{patient_name}}',
            '•   Usia            : {{age}}',
            '•   Alamat          : {{patient_address}}',
            '•   Pekerjaan       : {{patient_occupation}}',
            '•   RM              : {{mrn}}',
            '•   Tanggal MRS     : {{exam_date}}',
            '•   Ruangan         : {{department}}',
        ];

        $shapes = $this->textBoxShape(2, 'SlideTitle', 548640, 620000, 10800000, 720000, [
            ['text' => 'Identitas Pasien', 'size' => 3200, 'bold' => false],
        ]);
        $shapes .= $this->textBoxShape(3, 'IdentityBody', 548640, 1520000, 10800000, 4400000, array_map(
            static fn ($line) => ['text' => $line, 'size' => 2200, 'bold' => false, 'spcAft' => 800],
            $rows
        ));

        return $this->wrapSlide($shapes);
    }

    protected function slideSubjektifRps(): string
    {
        $shapes = $this->textBoxShape(2, 'SlideTitle', 548640, 480000, 11100000, 640000, [
            ['text' => 'Subjektif - Riwayat Penyakit Sekarang ({{exam_date_short}})', 'size' => 2600, 'bold' => true],
        ]);
        $shapes .= $this->textBoxShape(3, 'RpsBody', 548640, 1300000, 11100000, 5100000, [
            ['text' => '{{anamnesis_type}}', 'size' => 1900, 'bold' => true, 'spcAft' => 500],
            ['text' => 'Keluhan Utama  : {{chief_complaint}}', 'size' => 1900, 'bold' => true, 'spcAft' => 500],
            ['text' => 'Riwayat Penyakit Sekarang :', 'size' => 1900, 'bold' => true, 'spcAft' => 400],
            ['text' => '{{hpi}}', 'size' => 1650, 'bold' => false, 'spcAft' => 400],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slideSubjektifRiwayat(): string
    {
        $shapes = $this->textBoxShape(2, 'HistoryBody', 548640, 1150000, 11100000, 5200000, [
            ['text' => 'Riwayat Penyakit Dahulu :', 'size' => 1900, 'bold' => true, 'spcAft' => 250],
            ['text' => '{{pmh}}', 'size' => 1650, 'bold' => false, 'spcAft' => 550],
            ['text' => 'Riwayat Penyakit Keluarga :', 'size' => 1900, 'bold' => true, 'spcAft' => 250],
            ['text' => '{{family_history}}', 'size' => 1650, 'bold' => false, 'spcAft' => 550],
            ['text' => 'Riwayat Pengobatan :', 'size' => 1900, 'bold' => true, 'spcAft' => 250],
            ['text' => '{{medications}}', 'size' => 1650, 'bold' => false, 'spcAft' => 550],
            ['text' => 'Riwayat Alergi : {{allergies}}', 'size' => 1800, 'bold' => true, 'spcAft' => 450],
            ['text' => 'Riwayat Sosial : {{social_history}}', 'size' => 1800, 'bold' => true, 'spcAft' => 450],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slideObjektifTtv(): string
    {
        $shapes = $this->textBoxShape(2, 'SlideTitle', 548640, 480000, 11100000, 640000, [
            ['text' => 'Objektif - Pemeriksaan Fisik IGD ({{exam_date_short}})', 'size' => 2600, 'bold' => true],
        ]);
        $shapes .= $this->textBoxShape(3, 'TtvBody', 548640, 1450000, 11100000, 4600000, [
            ['text' => '•   Keadaan Umum  : {{general_condition}}', 'size' => 2000, 'bold' => true, 'spcAft' => 400],
            ['text' => '•   GCS           : {{gcs}}', 'size' => 2000, 'bold' => true, 'spcAft' => 900],
            ['text' => 'TTV', 'size' => 2000, 'bold' => true, 'spcAft' => 350],
            ['text' => '•   TD            : {{bp}} mmHg', 'size' => 1900, 'bold' => false, 'spcAft' => 300],
            ['text' => '•   Nadi          : {{hr}} x/menit', 'size' => 1900, 'bold' => false, 'spcAft' => 300],
            ['text' => '•   RR            : {{rr}} x/menit', 'size' => 1900, 'bold' => false, 'spcAft' => 300],
            ['text' => '•   SpO2          : {{spo2}} %', 'size' => 1900, 'bold' => false, 'spcAft' => 300],
            ['text' => '•   Suhu          : {{temp}} °C', 'size' => 1900, 'bold' => false, 'spcAft' => 300],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slideObjektifFisik2Kolom(): string
    {
        $shapes = $this->textBoxShape(2, 'LeftColumn', 548640, 1250000, 5400000, 5000000, [
            ['text' => 'Kepala / Leher', 'size' => 1800, 'bold' => true, 'spcAft' => 250],
            ['text' => '{{exam_head_neck}}', 'size' => 1450, 'bold' => false, 'spcAft' => 600],
            ['text' => 'Thorax', 'size' => 1800, 'bold' => true, 'spcAft' => 250],
            ['text' => '{{exam_thorax}}', 'size' => 1450, 'bold' => false, 'spcAft' => 300],
        ]);
        $shapes .= $this->textBoxShape(3, 'RightColumn', 6250000, 1250000, 5400000, 5000000, [
            ['text' => 'Abdomen', 'size' => 1800, 'bold' => true, 'spcAft' => 250],
            ['text' => '{{exam_abdomen}}', 'size' => 1450, 'bold' => false, 'spcAft' => 600],
            ['text' => 'Ekstremitas', 'size' => 1800, 'bold' => true, 'spcAft' => 250],
            ['text' => '{{exam_extremities}}', 'size' => 1450, 'bold' => false, 'spcAft' => 300],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slideLabDarah(): string
    {
        $shapes = $this->textBoxShape(2, 'SlideTitle', 548640, 420000, 11100000, 620000, [
            ['text' => 'Pemeriksaan Lab ({{exam_date_short}})', 'size' => 2800, 'bold' => true],
        ]);
        $shapes .= $this->borderedSlotShape(3, 'ImageSlot_lab_blood_image', 548640, 1220000, 6450000, 4800000, [
            ['text' => '{{lab_blood_table}}', 'size' => 1300, 'bold' => false],
        ]);
        $shapes .= $this->textBoxShape(4, 'LabBloodNotes', 7250000, 1220000, 4450000, 4900000, [
            ['text' => 'Darah Lengkap:', 'size' => 1500, 'bold' => false, 'spcAft' => 200],
            ['text' => '{{lab_blood_summary}}', 'size' => 1350, 'bold' => false, 'spcAft' => 450],
            ['text' => 'Kimia Darah:', 'size' => 1500, 'bold' => false, 'spcAft' => 200],
            ['text' => '{{lab_chemistry_summary}}', 'size' => 1350, 'bold' => false, 'spcAft' => 450],
            ['text' => 'Kesan:', 'size' => 1500, 'bold' => false, 'spcAft' => 200],
            ['text' => '{{lab_blood_impression}}', 'size' => 1350, 'bold' => false, 'spcAft' => 300],
        ]);

        return $this->wrapSlide($shapes);
    }

    protected function slideLabUrine(): string
    {
        $shapes = $this->textBoxShape(2, 'SlideTitle', 548640, 420000, 11100000, 620000, [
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
        $shapes = $this->textBoxShape(2, 'SlideTitle', 548640, 420000, 11100000, 620000, [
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
        $shapes = $this->textBoxShape(2, 'SlideTitle', 548640, 420000, 11100000, 620000, [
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

        $cols = [2850000, 3150000, 2900000, 2900000];
        $rowsXml = '';

        // Row 1: Identifikasi Masalah (span 2) | Daftar Masalah (span 2)
        $rowsXml .= $this->tableRow(500000, [
            $this->tableCell('Identifikasi Masalah', ['bold' => true, 'size' => 1400, 'align' => 'ctr', 'gridSpan' => 2]),
            $this->tableCell('', ['hMerge' => true]),
            $this->tableCell('Daftar Masalah', ['bold' => true, 'size' => 1400, 'align' => 'ctr', 'gridSpan' => 2]),
            $this->tableCell('', ['hMerge' => true]),
        ]);

        // Row 2: Subjektif | Objektif | Temporary Problem List | Permanent Problem List
        $rowsXml .= $this->tableRow(460000, [
            $this->tableCell('Subjektif', ['bold' => true, 'size' => 1400, 'align' => 'ctr']),
            $this->tableCell('Objektif', ['bold' => true, 'size' => 1400, 'align' => 'ctr']),
            $this->tableCell('Temporary Problem List', ['bold' => true, 'italic' => true, 'size' => 1400, 'align' => 'ctr']),
            $this->tableCell('Permanent Problem List', ['bold' => true, 'italic' => true, 'size' => 1400, 'align' => 'ctr']),
        ]);

        // Row 3: Content row
        $rowsXml .= $this->tableRow(5500000, [
            $this->tableCell("{{problem_id_subjective_{$suffix}}}", ['size' => 1150]),
            $this->tableCell("{{problem_id_objective_{$suffix}}}", ['size' => 1150]),
            $this->tableCell($tempTag, ['size' => 1150]),
            $this->tableCell($permTag, ['size' => 1150]),
        ]);

        $tbl = $this->tableGraphicFrame(2, 'ProblemTable_' . $suffix, 196000, 180000, 11800000, 6460000, $cols, $rowsXml);

        return $this->wrapSlide($tbl);
    }

    protected function slideAssessmentPrimaryAndSecondary1(): string
    {
        $cols = [1950000, 2450000, 2450000, 2450000, 2450000];
        $rowsXml = '';

        // Row 1: Assessment | Planning (span 4)
        $rowsXml .= $this->tableRow(520000, [
            $this->tableCell('Assessment', ['bold' => true, 'size' => 1400, 'align' => 'ctr']),
            $this->tableCell('Planning', ['bold' => true, 'size' => 1400, 'align' => 'ctr', 'gridSpan' => 4]),
            $this->tableCell('', ['hMerge' => true]),
            $this->tableCell('', ['hMerge' => true]),
            $this->tableCell('', ['hMerge' => true]),
        ]);

        // Row 2: Dx Utama : (rowSpan 3) | Pdx | Ptx | Pmx | Edukasi
        $rowsXml .= $this->tableRow(460000, [
            $this->tableCell('Dx Utama :', ['bold' => true, 'size' => 1350, 'rowSpan' => 3]),
            $this->tableCell('Diagnosis (Pdx)', ['bold' => true, 'size' => 1300, 'align' => 'ctr']),
            $this->tableCell('Terapi (Ptx)', ['bold' => true, 'size' => 1300, 'align' => 'ctr']),
            $this->tableCell('Monitoring (Pmx)', ['bold' => true, 'size' => 1300, 'align' => 'ctr']),
            $this->tableCell('Edukasi', ['bold' => true, 'size' => 1300, 'align' => 'ctr']),
        ]);

        // Row 3: Dx Utama Name (#D9D9D9 banner, span 4)
        $rowsXml .= $this->tableRow(420000, [
            $this->tableCell('', ['vMerge' => true]),
            $this->tableCell('{{dx_primary_name}}', ['bold' => true, 'size' => 1250, 'align' => 'ctr', 'fill' => 'D9D9D9', 'gridSpan' => 4]),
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
            $this->tableCell('{{dx_secondary_1_name}}', ['bold' => true, 'size' => 1250, 'align' => 'ctr', 'fill' => 'D9D9D9', 'gridSpan' => 4]),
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
            $this->tableCell('Assessment', ['bold' => true, 'size' => 1400, 'align' => 'ctr']),
            $this->tableCell('Planning', ['bold' => true, 'size' => 1400, 'align' => 'ctr', 'gridSpan' => 4]),
            $this->tableCell('', ['hMerge' => true]),
            $this->tableCell('', ['hMerge' => true]),
            $this->tableCell('', ['hMerge' => true]),
        ]);

        $rowsXml .= $this->tableRow(460000, [
            $this->tableCell('Dx Sekunder :', ['bold' => true, 'size' => 1350, 'rowSpan' => 5]),
            $this->tableCell('Diagnosis (Pdx)', ['bold' => true, 'size' => 1300, 'align' => 'ctr']),
            $this->tableCell('Terapi (Ptx)', ['bold' => true, 'size' => 1300, 'align' => 'ctr']),
            $this->tableCell('Monitoring (Pmx)', ['bold' => true, 'size' => 1300, 'align' => 'ctr']),
            $this->tableCell('Edukasi', ['bold' => true, 'size' => 1300, 'align' => 'ctr']),
        ]);

        $rowsXml .= $this->tableRow(420000, [
            $this->tableCell('', ['vMerge' => true]),
            $this->tableCell('{{dx_secondary_2_name}}', ['bold' => true, 'size' => 1250, 'align' => 'ctr', 'fill' => 'D9D9D9', 'gridSpan' => 4]),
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
            $this->tableCell('{{dx_secondary_3_name}}', ['bold' => true, 'size' => 1250, 'align' => 'ctr', 'fill' => 'D9D9D9', 'gridSpan' => 4]),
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
            $this->tableCell('Assessment', ['bold' => true, 'size' => 1400, 'align' => 'ctr']),
            $this->tableCell('Planning', ['bold' => true, 'size' => 1400, 'align' => 'ctr', 'gridSpan' => 4]),
            $this->tableCell('', ['hMerge' => true]),
            $this->tableCell('', ['hMerge' => true]),
            $this->tableCell('', ['hMerge' => true]),
        ]);

        $rowsXml .= $this->tableRow(460000, [
            $this->tableCell('Dx Komplikasi :', ['bold' => true, 'size' => 1350, 'rowSpan' => 3]),
            $this->tableCell('Diagnosis (Pdx)', ['bold' => true, 'size' => 1300, 'align' => 'ctr']),
            $this->tableCell('Terapi (Ptx)', ['bold' => true, 'size' => 1300, 'align' => 'ctr']),
            $this->tableCell('Monitoring (Pmx)', ['bold' => true, 'size' => 1300, 'align' => 'ctr']),
            $this->tableCell('Edukasi', ['bold' => true, 'size' => 1300, 'align' => 'ctr']),
        ]);

        $rowsXml .= $this->tableRow(420000, [
            $this->tableCell('', ['vMerge' => true]),
            $this->tableCell('{{dx_complication_name}}', ['bold' => true, 'size' => 1250, 'align' => 'ctr', 'fill' => 'D9D9D9', 'gridSpan' => 4]),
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

    protected function wrapSlide(string $innerShapesXml): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">'
            . '<p:cSld>'
            . '<p:bg><p:bgPr><a:solidFill><a:srgbClr val="FFFFFF"/></a:solidFill><a:effectLst/></p:bgPr></p:bg>'
            . '<p:spTree>'
            . '<p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>'
            . '<p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/><a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr>'
            . $innerShapesXml
            . '</p:spTree>'
            . '</p:cSld>'
            . '<p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr>'
            . '</p:sld>';
    }

    protected function textBoxShape(int $id, string $name, int $x, int $y, int $cx, int $cy, array $paragraphs): string
    {
        return $this->buildShape($id, $name, $x, $y, $cx, $cy, $paragraphs, false);
    }

    protected function borderedSlotShape(int $id, string $name, int $x, int $y, int $cx, int $cy, array $paragraphs): string
    {
        return $this->buildShape($id, $name, $x, $y, $cx, $cy, $paragraphs, true);
    }

    protected function buildShape(int $id, string $name, int $x, int $y, int $cx, int $cy, array $paragraphs, bool $withBorder): string
    {
        $escName = htmlspecialchars($name, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $fillAndBorder = $withBorder
            ? '<a:solidFill><a:srgbClr val="F8FAFC"/></a:solidFill><a:ln w="9525"><a:solidFill><a:srgbClr val="CBD5E1"/></a:solidFill></a:ln>'
            : '<a:noFill/>';

        $pXml = '';
        foreach ($paragraphs as $p) {
            $txt = htmlspecialchars((string) $p['text'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $sz = (int) ($p['size'] ?? 1500);
            $b = ! empty($p['bold']) ? ' b="1"' : '';
            $algn = ! empty($p['align']) ? ' algn="' . $p['align'] . '"' : '';
            $spcAft = isset($p['spcAft']) ? '<a:spcAft><a:spcPts val="' . (int) $p['spcAft'] . '"/></a:spcAft>' : '';
            $pXml .= "<a:p><a:pPr{$algn}>{$spcAft}</a:pPr><a:r><a:rPr lang=\"id-ID\" sz=\"{$sz}\"{$b}><a:solidFill><a:srgbClr val=\"000000\"/></a:solidFill><a:latin typeface=\"Arial\"/></a:rPr><a:t xml:space=\"preserve\">{$txt}</a:t></a:r></a:p>";
        }

        return "<p:sp>"
            . "<p:nvSpPr><p:cNvPr id=\"{$id}\" name=\"{$escName}\"/><p:cNvSpPr txBox=\"1\"/><p:nvPr/></p:nvSpPr>"
            . "<p:spPr><a:xfrm><a:off x=\"{$x}\" y=\"{$y}\"/><a:ext cx=\"{$cx}\" cy=\"{$cy}\"/></a:xfrm>"
            . "<a:prstGeom prst=\"rect\"><a:avLst/></a:prstGeom>{$fillAndBorder}</p:spPr>"
            . "<p:txBody><a:bodyPr wrap=\"square\" lIns=\"91440\" tIns=\"68580\" rIns=\"91440\" bIns=\"68580\"><a:normAutofit fontScale=\"85000\" lnSpcReduction=\"10000\"/></a:bodyPr><a:lstStyle/>{$pXml}</p:txBody>"
            . "</p:sp>";
    }

    protected function tableGraphicFrame(int $id, string $name, int $x, int $y, int $cx, int $cy, array $colWidths, string $rowsXml): string
    {
        $escName = htmlspecialchars($name, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $gridCols = '';
        foreach ($colWidths as $w) {
            $gridCols .= "<a:gridCol w=\"{$w}\"/>";
        }

        return "<p:graphicFrame>"
            . "<p:nvGraphicFramePr><p:cNvPr id=\"{$id}\" name=\"{$escName}\"/><p:cNvGraphicFramePr><a:graphicFrameLocks noGrp=\"1\"/></p:cNvGraphicFramePr><p:nvPr/></p:nvGraphicFramePr>"
            . "<p:xfrm><a:off x=\"{$x}\" y=\"{$y}\"/><a:ext cx=\"{$cx}\" cy=\"{$cy}\"/></p:xfrm>"
            . "<a:graphic><a:graphicData uri=\"http://schemas.openxmlformats.org/drawingml/2006/table\">"
            . "<a:tbl><a:tblPr/><a:tblGrid>{$gridCols}</a:tblGrid>{$rowsXml}</a:tbl>"
            . "</a:graphicData></a:graphic>"
            . "</p:graphicFrame>";
    }

    protected function tableRow(int $height, array $cellsXml): string
    {
        return "<a:tr h=\"{$height}\">" . implode('', $cellsXml) . '</a:tr>';
    }

    protected function tableCell(string $text, array $opts = []): string
    {
        $attrs = '';
        if (! empty($opts['gridSpan'])) {
            $attrs .= ' gridSpan="' . (int) $opts['gridSpan'] . '"';
        }
        if (! empty($opts['rowSpan'])) {
            $attrs .= ' rowSpan="' . (int) $opts['rowSpan'] . '"';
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
        $algn = ! empty($opts['align']) ? ' algn="' . $opts['align'] . '"' : '';
        $fill = $opts['fill'] ?? 'FFFFFF';
        $escText = htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $borders = '<a:lnL w="6350"><a:solidFill><a:srgbClr val="000000"/></a:solidFill></a:lnL>'
            . '<a:lnR w="6350"><a:solidFill><a:srgbClr val="000000"/></a:solidFill></a:lnR>'
            . '<a:lnT w="6350"><a:solidFill><a:srgbClr val="000000"/></a:solidFill></a:lnT>'
            . '<a:lnB w="6350"><a:solidFill><a:srgbClr val="000000"/></a:solidFill></a:lnB>';

        return "<a:tc{$attrs}>"
            . "<a:txBody><a:bodyPr wrap=\"square\"/><a:lstStyle/>"
            . "<a:p><a:pPr{$algn}/><a:r><a:rPr lang=\"id-ID\" sz=\"{$sz}\"{$b}{$i}><a:solidFill><a:srgbClr val=\"000000\"/></a:solidFill><a:latin typeface=\"Arial\"/></a:rPr><a:t xml:space=\"preserve\">{$escText}</a:t></a:r></a:p>"
            . "</a:txBody>"
            . "<a:tcPr marL=\"91440\" marR=\"91440\" marT=\"68580\" marB=\"68580\" anchor=\"t\">{$borders}<a:solidFill><a:srgbClr val=\"{$fill}\"/></a:solidFill></a:tcPr>"
            . "</a:tc>";
    }

    protected function contentTypesXml(int $slideCount): string
    {
        $slideOverrides = '';
        for ($i = 1; $i <= $slideCount; $i++) {
            $slideOverrides .= "<Override PartName=\"/ppt/slides/slide{$i}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.presentationml.slide+xml\"/>";
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Default Extension="png" ContentType="image/png"/>'
            . '<Default Extension="jpg" ContentType="image/jpeg"/>'
            . '<Default Extension="jpeg" ContentType="image/jpeg"/>'
            . '<Override PartName="/ppt/presentation.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml"/>'
            . '<Override PartName="/ppt/slideMasters/slideMaster1.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slideMaster+xml"/>'
            . '<Override PartName="/ppt/slideLayouts/slideLayout1.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slideLayout+xml"/>'
            . '<Override PartName="/ppt/theme/theme1.xml" ContentType="application/vnd.openxmlformats-officedocument.theme+xml"/>'
            . '<Override PartName="/ppt/presProps.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.presProps+xml"/>'
            . '<Override PartName="/ppt/viewProps.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.viewProps+xml"/>'
            . '<Override PartName="/ppt/tableStyles.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.tableStyles+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            . $slideOverrides
            . '</Types>';
    }

    protected function rootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="ppt/presentation.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>';
    }

    protected function presentationXml(int $slideCount): string
    {
        $sldIds = '';
        for ($i = 1; $i <= $slideCount; $i++) {
            $id = 255 + $i;
            $rId = 'rId' . ($i + 1);
            $sldIds .= "<p:sldId id=\"{$id}\" r:id=\"{$rId}\"/>";
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<p:presentation xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">'
            . '<p:sldMasterIdLst><p:sldMasterId id="2147483648" r:id="rId1"/></p:sldMasterIdLst>'
            . '<p:sldIdLst>' . $sldIds . '</p:sldIdLst>'
            . '<p:sldSz cx="12192000" cy="6858000"/>'
            . '<p:notesSz cx="6858000" cy="9144000"/>'
            . '</p:presentation>';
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
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $rels
            . '</Relationships>';
    }

    protected function slideRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideLayout" Target="../slideLayouts/slideLayout1.xml"/>'
            . '</Relationships>';
    }

    protected function slideMasterXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<p:sldMaster xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">'
            . '<p:cSld><p:bg><p:bgRef idx="1001"><a:schemeClr val="bg1"/></p:bgRef></p:bg>'
            . '<p:spTree><p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>'
            . '<p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/><a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr>'
            . '</p:spTree></p:cSld>'
            . '<p:clrMap bg1="lt1" tx1="dk1" bg2="lt2" tx2="dk2" accent1="accent1" accent2="accent2" accent3="accent3" accent4="accent4" accent5="accent5" accent6="accent6" hlink="hlink" folHlink="folHlink"/>'
            . '<p:sldLayoutIdLst><p:sldLayoutId id="2147483649" r:id="rId1"/></p:sldLayoutIdLst>'
            . '</p:sldMaster>';
    }

    protected function slideMasterRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideLayout" Target="../slideLayouts/slideLayout1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/theme" Target="../theme/theme1.xml"/>'
            . '</Relationships>';
    }

    protected function slideLayoutXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<p:sldLayout xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" type="blank" preserve="1">'
            . '<p:cSld name="Morning Report Clean">'
            . '<p:spTree><p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>'
            . '<p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/><a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr>'
            . '</p:spTree></p:cSld><p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr></p:sldLayout>';
    }

    protected function slideLayoutRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideMaster" Target="../slideMasters/slideMaster1.xml"/>'
            . '</Relationships>';
    }

    protected function themeXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<a:theme xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" name="Morning Report Academic">'
            . '<a:themeElements>'
            . '<a:clrScheme name="Clinical">'
            . '<a:dk1><a:srgbClr val="000000"/></a:dk1>'
            . '<a:lt1><a:srgbClr val="FFFFFF"/></a:lt1>'
            . '<a:dk2><a:srgbClr val="1E293B"/></a:dk2>'
            . '<a:lt2><a:srgbClr val="F8FAFC"/></a:lt2>'
            . '<a:accent1><a:srgbClr val="2563EB"/></a:accent1>'
            . '<a:accent2><a:srgbClr val="0EA5E9"/></a:accent2>'
            . '<a:accent3><a:srgbClr val="10B981"/></a:accent3>'
            . '<a:accent4><a:srgbClr val="F59E0B"/></a:accent4>'
            . '<a:accent5><a:srgbClr val="6366F1"/></a:accent5>'
            . '<a:accent6><a:srgbClr val="D9D9D9"/></a:accent6>'
            . '<a:hlink><a:srgbClr val="2563EB"/></a:hlink>'
            . '<a:folHlink><a:srgbClr val="1D4ED8"/></a:folHlink>'
            . '</a:clrScheme>'
            . '<a:fontScheme name="Arial">'
            . '<a:majorFont><a:latin typeface="Arial"/><a:ea typeface=""/><a:cs typeface=""/></a:majorFont>'
            . '<a:minorFont><a:latin typeface="Arial"/><a:ea typeface=""/><a:cs typeface=""/></a:minorFont>'
            . '</a:fontScheme>'
            . '<a:fmtScheme name="Clean">'
            . '<a:fillStyleLst><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:fillStyleLst>'
            . '<a:lnStyleLst><a:ln w="9525"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln><a:ln w="19050"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln><a:ln w="25400"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln></a:lnStyleLst>'
            . '<a:effectStyleLst><a:effectStyle><a:effectLst/></a:effectStyle><a:effectStyle><a:effectLst/></a:effectStyle><a:effectStyle><a:effectLst/></a:effectStyle></a:effectStyleLst>'
            . '<a:bgFillStyleLst><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:bgFillStyleLst>'
            . '</a:fmtScheme>'
            . '</a:themeElements></a:theme>';
    }

    protected function presPropsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<p:presProps xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"/>';
    }

    protected function viewPropsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<p:viewProps xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"/>';
    }

    protected function tableStylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<a:tblStyleLst xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" def="{5C22544A-7EE6-4342-B048-85BDC9FD1C3A}"/>';
    }

    protected function corePropsXml(string $title): string
    {
        $t = htmlspecialchars($title, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . "<dc:title>{$t}</dc:title>"
            . '<dc:creator>AI SOAP Generator</dc:creator>'
            . '</cp:coreProperties>';
    }

    protected function appPropsXml(int $slideCount): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties">'
            . '<Application>AI SOAP Generator</Application>'
            . "<Slides>{$slideCount}</Slides>"
            . '</Properties>';
    }
}
