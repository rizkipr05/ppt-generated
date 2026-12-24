<?php

namespace Tests\Unit;

use App\Models\PptTemplate;
use App\Models\SoapDetail;
use App\Models\SoapRecord;
use App\Services\DefaultPptTemplateBuilder;
use App\Services\PptGeneratorService;
use App\Services\WhoGrowthChartService;
use DOMDocument;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class PptGeneratorServiceTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = storage_path('app/private/test_ppt_'.uniqid());
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            $files = glob($this->tempDir.'/*');
            if (is_array($files)) {
                foreach ($files as $file) {
                    @unlink($file);
                }
            }
            @rmdir($this->tempDir);
        }

        parent::tearDown();
    }

    public function test_builds_both_12_slide_and_15_slide_morning_report_templates_and_generates_valid_pptx(): void
    {
        /** @var DefaultPptTemplateBuilder $builder */
        $builder = app(DefaultPptTemplateBuilder::class);
        /** @var PptGeneratorService $generator */
        $generator = app(PptGeneratorService::class);

        // 1. Template Morning Report 2 (12 Slide)
        $tpl12 = $this->tempDir.'/template_12.pptx';
        $meta12 = $builder->buildTemplateStandard12($tpl12, 'RSUD Harapan Medika');
        $this->assertSame(12, $meta12['slide_count']);

        // 2. Contoh Lengkap Morning Report (15 Slide)
        $tpl15 = $this->tempDir.'/template_15.pptx';
        $meta15 = $builder->buildTemplateComplete15($tpl15, 'RSUD Harapan Medika');
        $this->assertSame(15, $meta15['slide_count']);

        // Sample slot image (EKG) and extra image
        $ekgImg = $this->tempDir.'/ekg.png';
        $img = imagecreatetruecolor(300, 180);
        imagefill($img, 0, 0, imagecolorallocate($img, 240, 248, 255));
        imagepng($img, $ekgImg);
        imagedestroy($img);

        $data = [
            'hospital_name' => 'RSUD Harapan Medika',
            'report_title' => 'MORNING REPORT',
            'department' => 'IGD dan Safir',
            'doctor_name' => 'dr. Andi Pratama, Sp.PD',
            'exam_date' => '23 November 2026',
            'exam_date_short' => '23/11/2026',
            'exam_date_day_short' => 'Senin, 23/11/2026',
            'patient_name' => 'Ny. Contoh Fiktif',
            'mrn' => 'RM-998877',
            'gender' => 'Perempuan',
            'age' => '54 tahun',
            'patient_address' => 'Jl. Kesehatan No. 10',
            'patient_occupation' => 'Penjual Nasi',
            'anamnesis_type' => 'Autoanamnesis',
            'chief_complaint' => 'Lemas seluruh badan',
            'hpi' => 'Lemas selama 3 hari disertai sering BAK malam hari.',
            'pmh' => 'DM (+) tidak kontrol rutin',
            'family_history' => 'Ibu riwayat jantung',
            'medications' => 'Pasien lupa',
            'allergies' => 'Disangkal',
            'social_history' => 'Merokok (-), alkohol (-)',
            'general_condition' => 'Lemah',
            'gcs' => '456',
            'bp' => '105/79',
            'hr' => '119',
            'rr' => '22',
            'spo2' => '98',
            'temp' => '37.0',
            'exam_head_neck' => 'A/I/C/D: -/-/-/+',
            'exam_thorax' => 'Cor: S1/S2 tunggal | Pulmo: Vesikuler +/+',
            'exam_abdomen' => 'Distended (-), Bising usus (+)',
            'exam_extremities' => 'Akral hangat kering merah, CRT <2 detik',
            'lab_blood_table' => 'GDA >600, Na 120, K 2.7',
            'lab_blood_summary' => 'Hematokrit 34.3 (L)',
            'lab_chemistry_summary' => 'GDA >600 (HH)',
            'lab_blood_impression' => 'Hiperglikemia berat & hipokalemia',
            'lab_urine_table' => 'Glukosa 4+, Leukosit 3+',
            'lab_urine_summary' => 'Bakteri 51674.6 (H)',
            'lab_urine_impression' => 'Mengarah pada ISK',
            'ekg_image_note' => 'Lampiran EKG',
            'ekg_findings' => 'HR 99x/menit, irama sinus',
            'cxr_image_note' => 'Lampiran CXR',
            'cxr_findings' => 'Normal tak tampak kelainan',
            'problem_id_subjective_1' => 'KU: Lemas seluruh badan',
            'problem_id_objective_1' => 'TD 105/79, GDA >600',
            'temporary_problem_list' => '1. Hiperglikemia berat',
            'permanent_problem_list' => 'DM Hiperglikemi, ISK',
            'problem_id_subjective_2' => 'RPD: DM tidak terkontrol',
            'problem_id_objective_2' => 'Lab Urine: Leukosituria',
            'temporary_problem_list_2' => '',
            'permanent_problem_list_2' => '',
            'dx_primary_name' => 'DM Hiperglikemi',
            'dx_primary_pdx' => 'GDA serial, BGA',
            'dx_primary_ptx' => 'IV NaCl 0,9% 500ml',
            'dx_primary_pmx' => 'TD, Nadi, Status mental',
            'dx_primary_edu' => 'Kepatuhan obat & nutrisi',
            'dx_secondary_1_name' => 'ISK',
            'dx_secondary_1_pdx' => 'Kultur urin',
            'dx_secondary_1_ptx' => 'IV Levofloxacin 1x750mg',
            'dx_secondary_1_pmx' => 'Status hidrasi',
            'dx_secondary_1_edu' => 'Hygiene genitalia',
            'dx_secondary_2_name' => 'Hipokalemia',
            'dx_secondary_2_pdx' => 'EKG serial',
            'dx_secondary_2_ptx' => 'IV RL + KCl 25 mEq',
            'dx_secondary_2_pmx' => 'TTV & respon kalium',
            'dx_secondary_2_edu' => 'Kepatuhan pengobatan',
            'dx_secondary_3_name' => 'Hiponatremia',
            'dx_secondary_3_pdx' => 'SE serial',
            'dx_secondary_3_ptx' => 'Kapsul garam 6 gr/hari',
            'dx_secondary_3_pmx' => 'Kesadaran & neurologis',
            'dx_secondary_3_edu' => 'Kepatuhan pengobatan',
            'dx_complication_name' => 'Tinea corporis',
            'dx_complication_pdx' => 'KOH 10-20%',
            'dx_complication_ptx' => 'Ketoconazole 2% cream',
            'dx_complication_pmx' => 'Keluhan pasien',
            'dx_complication_edu' => 'Menjaga area kulit kering',
        ];

        $out12 = $this->tempDir.'/out_12.pptx';
        $res12 = $generator->generateFromData($tpl12, $out12, $data);
        $this->assertSame(12, $res12['slide_count']);
        $this->assertValidPptxArchive($out12, 'Ny. Contoh Fiktif', 'DM Hiperglikemi', false);

        $out15 = $this->tempDir.'/out_15.pptx';
        $res15 = $generator->generateFromData($tpl15, $out15, $data, [
            ['path' => $ekgImg, 'caption' => 'EKG IGD', 'slot' => 'ekg_image'],
        ]);
        $this->assertSame(15, $res15['slide_count']);
        $this->assertValidPptxArchive($out15, 'Ny. Contoh Fiktif', 'Tinea corporis', true);

        // Verifikasi ekstraksi preview slide-by-slide
        $preview = $generator->extractPreviewSlides($out15);
        $this->assertCount(15, $preview['slides']);
        $this->assertSame('Identitas Pasien', $preview['slides'][0]['label']);
        $this->assertStringContainsString('CXR', (string) ($preview['slides'][8]['label'] ?? ''));

        $slide8Images = array_filter($preview['slides'][7]['elements'], static fn ($e) => $e['type'] === 'image');
        $this->assertNotEmpty($slide8Images, 'Slide 8 harus menampilkan gambar EKG pada preview.');
        $firstImg = array_values($slide8Images)[0];
        $this->assertStringStartsWith('data:image/png;base64,', $firstImg['data_uri']);

        $slide12Tables = array_filter($preview['slides'][11]['elements'], static fn ($e) => $e['type'] === 'table');
        $this->assertNotEmpty($slide12Tables, 'Slide 12 harus menampilkan tabel Assessment/Planning pada preview.');
        $tbl = array_values($slide12Tables)[0];
        $this->assertSame('#D9D9D9', $tbl['rows'][2][0]['bg']);
        $this->assertSame('DM Hiperglikemi', $tbl['rows'][2][0]['lines'][0]['text']);
    }

    public function test_preserves_hospital_shell_when_template_has_no_placeholders(): void
    {
        /** @var DefaultPptTemplateBuilder $builder */
        $builder = app(DefaultPptTemplateBuilder::class);
        /** @var PptGeneratorService $generator */
        $generator = app(PptGeneratorService::class);

        $rawTemplate = $this->tempDir.'/shell_only_template.pptx';
        $builder->buildTemplateStandard12($rawTemplate, 'RS Contoh');

        $zip = new ZipArchive;
        $zip->open($rawTemplate);
        for ($i = 1; $i <= 12; $i++) {
            $xml = $zip->getFromName("ppt/slides/slide{$i}.xml");
            if (is_string($xml)) {
                $cleaned = preg_replace('/\{\{[a-zA-Z0-9_]+\}\}/', 'Judul Resmi RS', $xml);
                $zip->addFromString("ppt/slides/slide{$i}.xml", $cleaned);
            }
        }
        $zip->close();

        $inspection = $generator->inspectTemplate($rawTemplate);
        $this->assertSame([], $inspection['detected_placeholders']);

        $outputPath = $this->tempDir.'/generated_shell_mode.pptx';
        $result = $generator->generateFromData($rawTemplate, $outputPath, [
            'hospital_name' => 'RSUD Harapan Medika',
            'report_title' => 'MORNING REPORT',
            'department' => 'Kardiologi',
            'doctor_name' => 'dr. Rina Kusuma, Sp.JP',
            'exam_date' => '02 Desember 2026',
            'patient_name' => 'Bambang Sutrisno (Fiktif)',
            'mrn' => 'RM-2026-0005',
            'gender' => 'Laki-laki',
            'age' => '51 tahun',
            'chief_complaint' => 'Nyeri dada kiri',
            'dx_primary_name' => 'NSTEMI',
            'morning_report_narrative' => 'Pasien laki-laki 51 tahun dengan NSTEMI dirawat di ICCU.',
        ]);

        $this->assertSame('hospital_shell_preserved', $result['mode']);
        $this->assertGreaterThanOrEqual(8, $result['slide_count']);
        $this->assertValidPptxArchive($outputPath, 'Bambang Sutrisno (Fiktif)', 'NSTEMI', false);
    }

    private function assertValidPptxArchive(string $pptxPath, string $expectedPatient, string $expectedDx, bool $expectImage): void
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($pptxPath) === true);

        $foundPatient = false;
        $foundDx = false;
        $hasImage = false;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (! is_string($name)) {
                continue;
            }
            if (str_starts_with($name, 'ppt/media/soap_attachment_')) {
                $hasImage = true;
            }
            if (str_ends_with($name, '.xml') || str_ends_with($name, '.rels')) {
                $xml = (string) $zip->getFromIndex($i);
                $dom = new DOMDocument;
                $this->assertTrue(@$dom->loadXML($xml), "XML tidak valid pada {$name}");
                if (str_starts_with($name, 'ppt/slides/slide')) {
                    $this->assertDoesNotMatchRegularExpression('/\{\{[a-zA-Z0-9_]+\}\}/', $xml, "Placeholder tertinggal pada {$name}");
                    if (str_contains($xml, $expectedPatient)) {
                        $foundPatient = true;
                    }
                    if (str_contains($xml, $expectedDx)) {
                        $foundDx = true;
                    }
                }
            }
        }

        $zip->close();

        $this->assertTrue($foundPatient, 'Data pasien harus tertulis pada slide PPTX.');
        $this->assertTrue($foundDx, 'Diagnosis harus tertulis pada slide/tabel PPTX.');
        if ($expectImage) {
            $this->assertTrue($hasImage, 'Gambar klinis slot harus disematkan ke ppt/media/.');
        }
    }

    public function test_unslotted_clinical_images_fill_empty_exam_slots_first_before_appending_slide(): void
    {
        $tmpDir = sys_get_temp_dir().'/ppt_fallback_slot_'.uniqid();
        mkdir($tmpDir, 0777, true);

        $templatePath = $tmpDir.'/standard12.pptx';
        $outputSinglePath = $tmpDir.'/output_single.pptx';
        $outputOverflowPath = $tmpDir.'/output_overflow.pptx';
        $imgPath = $tmpDir.'/exam.png';

        $im = imagecreatetruecolor(200, 120);
        imagepng($im, $imgPath);
        imagedestroy($im);

        $builder = app(DefaultPptTemplateBuilder::class);
        $builder->buildTemplateStandard12($templatePath, 'RS Demo');

        $svc = app(PptGeneratorService::class);

        // 1 foto unslotted pada Template 12 Slide harus masuk ke Slide 6 (slot lab_blood_image), bukan bikin slide baru
        $singleRes = $svc->generateFromData(
            $templatePath,
            $outputSinglePath,
            ['patient_name' => 'Pasien Uji', 'dx_primary_name' => 'Pneumonia'],
            [
                ['path' => $imgPath, 'caption' => 'Hasil Lab', 'slot' => null],
            ]
        );

        $this->assertSame(12, $singleRes['slide_count']);
        $singlePreview = $svc->extractPreviewSlides($outputSinglePath);
        $slide6Images = array_filter($singlePreview['slides'][5]['elements'], fn ($el) => ($el['type'] ?? '') === 'image');
        $this->assertCount(1, $slide6Images);

        // Jika slot template sudah penuh (2 slot pada Template 12 Slide), barulah sisa gambar dibuatkan slide lampiran
        $overflowRes = $svc->generateFromData(
            $templatePath,
            $outputOverflowPath,
            ['patient_name' => 'Pasien Uji', 'dx_primary_name' => 'Pneumonia'],
            [
                ['path' => $imgPath, 'caption' => 'Lab Darah', 'slot' => null],
                ['path' => $imgPath, 'caption' => 'Lab Urin', 'slot' => null],
                ['path' => $imgPath, 'caption' => 'EKG', 'slot' => 'ekg_image'],
            ]
        );

        $this->assertSame(13, $overflowRes['slide_count']);
        $overflowPreview = $svc->extractPreviewSlides($outputOverflowPath);
        $lastSlide = end($overflowPreview['slides']);
        $imagesOnLastSlide = array_filter($lastSlide['elements'], fn ($el) => ($el['type'] ?? '') === 'image');
        $this->assertCount(1, $imagesOnLastSlide);

        @unlink($templatePath);
        @unlink($outputSinglePath);
        @unlink($outputOverflowPath);
        @unlink($imgPath);
        @rmdir($tmpDir);
    }

    public function test_handles_string_diagnoses_and_cascades_problem_tables_and_row_heights(): void
    {
        /** @var DefaultPptTemplateBuilder $builder */
        $builder = app(DefaultPptTemplateBuilder::class);
        /** @var PptGeneratorService $svc */
        $svc = app(PptGeneratorService::class);

        $tpl = $this->tempDir.'/complete15.pptx';
        $builder->buildTemplateComplete15($tpl, 'RS Demo');
        $preview = $svc->extractPreviewSlides($tpl);

        // Slide 10 (index 9) is Problem Table 1: header rows must be compact, content row must dominate
        $slide10Tbl = collect($preview['slides'][9]['elements'])->firstWhere('type', 'table');
        $this->assertNotNull($slide10Tbl);
        $this->assertCount(3, $slide10Tbl['row_heights']);
        $this->assertLessThan(12.0, $slide10Tbl['row_heights'][0]);
        $this->assertLessThan(12.0, $slide10Tbl['row_heights'][1]);
        $this->assertGreaterThan(75.0, $slide10Tbl['row_heights'][2]);

        // Simulate a SoapRecord where AI returned string dx_* and incomplete problem_id_subjective_2
        $detail = new SoapDetail([
            'chief_complaint' => 'Sesak',
            'associated_symptoms' => 'Nyeri dada kiri, batuk darah segar',
            'past_medical_history' => 'Hipertensi, DM',
            'hospitalization_history' => 'gapernah',
            'family_history' => 'Tidak ada',
            'medication_history' => 'Amlodipin',
            'allergy_history' => 'Tidak ada',
            'social_history' => 'Merokok 1 batang/hari',
            'general_condition' => 'Gelisah',
            'gcs' => '456',
            'blood_pressure' => '155/90',
            'heart_rate' => '119',
            'oxygen_saturation' => '98',
            'temperature' => '36',
            'exam_head_neck' => 'Anemis/Icterus/Cyanosis/Dyspnea: +/-/-/+, Pembesaran kelenjar tiroid D/S (-), Deviasi trakea (-)',
            'exam_thorax' => 'Cor: S1/S2 tunggal, murmur (-), gallop (-). Pulmo: Vesikuler +/+, Rhonki +/+, Wheezing +/+',
            'exam_abdomen' => 'I: Distended (-), simetris (-); A: Bising Usus (+) normal; P: Redup (-), massa (-)',
            'exam_extremities' => 'Turgor kulit normal. Ekstremitas atas: Akral dingin kering pucat, CRT >2 detik, Edema (-/-)',
            'diagnosis' => 'Suspek Edema Paru',
            'morning_report_structured_json' => [
                'hpi' => 'Pasien mengeluh sesak sejak 2 bulan dan memberat hari ini.',
                'problem_id_subjective_1' => 'Sesak napas memberat hari ini',
                'problem_id_objective_1' => 'Gelisah, akral dingin pucat',
                'problem_id_subjective_2' => 'Penurunan kesadaran, sulit diajak komunikasi',
                'temporary_problem_list' => '[Belum terisi / perlu konfirmasi klinis]',
                'permanent_problem_list' => '[Belum terisi / perlu konfirmasi klinis]',
                'dx_primary' => '[Belum terisi / perlu konfirmasi klinis]',
                'dx_secondary_1' => 'Hipertensi',
                'dx_secondary_2' => 'Diabetes Melitus',
                'dx_secondary_3' => 'Batu ginjal',
            ],
        ]);

        $record = new SoapRecord([
            'soap_code' => 'SOAP-TEST-01',
            'department' => 'IGD',
            'exam_date' => now(),
        ]);
        $record->setRelation('detail', $detail);

        $placeholders = $svc->buildPlaceholdersForSoap($record);
        $this->assertStringContainsString('KU : Sesak', $placeholders['problem_id_subjective_1']);
        $this->assertStringContainsString('TD : 155/90 mmHg', $placeholders['problem_id_objective_1']);
        $this->assertStringContainsString('SpO2 : 98%', $placeholders['problem_id_objective_1']);
        $this->assertStringContainsString('Suhu : 36°C', $placeholders['problem_id_objective_1']);
        $this->assertStringContainsString('Kepala / Leher → Anemis (+), Dyspnea (+)', $placeholders['problem_id_objective_1']);
        $this->assertStringContainsString('Thorax → Rhonki +/+, Wheezing +/+', $placeholders['problem_id_objective_1']);
        $this->assertStringNotContainsString('Abdomen →', $placeholders['problem_id_objective_1']);
        $this->assertStringContainsString('Ekstremitas → Akral dingin kering pucat, CRT >2 detik', $placeholders['problem_id_objective_1']);
        $this->assertStringContainsString('RPD : Hipertensi, DM', $placeholders['problem_id_subjective_2']);
        $this->assertStringNotContainsString('Riwayat MRS', $placeholders['problem_id_subjective_2']);
        $this->assertStringContainsString('R. Sosial : Merokok 1 batang/hari', $placeholders['problem_id_subjective_2']);
        $this->assertSame('', $placeholders['temporary_problem_list']);
        $this->assertSame('Suspek Edema Paru', $placeholders['permanent_problem_list']);
        $this->assertSame('', $placeholders['problem_id_objective_2']);
        $this->assertSame('', $placeholders['temporary_problem_list_2']);
        $this->assertSame('', $placeholders['permanent_problem_list_2']);
        $this->assertSame('Suspek Edema Paru', $placeholders['dx_primary_name']);
        $this->assertSame('Hipertensi', $placeholders['dx_secondary_1_name']);
        $this->assertSame('Diabetes Melitus', $placeholders['dx_secondary_2_name']);
        $this->assertSame('Batu ginjal', $placeholders['dx_secondary_3_name']);

        // Verify Slide 5 hierarchical physical exam bullets and Slide 1/2/10/12 styling
        $this->assertStringContainsString("•   Cor\n    ○   A : S1/S2 tunggal", $placeholders['exam_thorax']);
        $this->assertStringContainsString("•   Pulmo\n    ○   A : Vesikuler +/+, Rhonki +/+, Wheezing +/+", $placeholders['exam_thorax']);
        $this->assertStringContainsString('•   A/I/C/D : +/-/-/+', $placeholders['exam_head_neck']);
        $this->assertStringContainsString('•   Pembesaran kelenjar tiroid D/S: -/-', $placeholders['exam_head_neck']);
        $this->assertStringContainsString('•   Deviasi trakea : -', $placeholders['exam_head_neck']);

        // Verify generated PPTX renders inline bold labels on Slide 10 (index 9)
        $outPptx = $this->tempDir.'/slide10_format.pptx';
        $svc->generateFromData($tpl, $outPptx, $placeholders);
        $outPreview = $svc->extractPreviewSlides($outPptx);

        // Slide 1: two-column aligned identity labels & values
        $this->assertCount(3, $outPreview['slides'][0]['elements']);

        // Slide 2: Keluhan Utama label is bold while value is regular
        $slide2Rps = $outPreview['slides'][1]['elements'][1]['paragraphs'];
        $this->assertTrue($slide2Rps[1]['runs'][0]['bold']);
        $this->assertSame('Keluhan Utama  :', $slide2Rps[1]['runs'][0]['text']);
        $this->assertFalse($slide2Rps[1]['runs'][1]['bold']);

        // Slide 3: hanging-indent bullet for PMH and inline bold label for Riwayat Alergi
        $slide3History = $outPreview['slides'][2]['elements'][0]['paragraphs'];
        $this->assertSame('•', $slide3History[1]['list_marker']);
        $this->assertGreaterThan(0, $slide3History[1]['marker_width_pt']);
        $alergiPara = collect($slide3History)->first(fn ($p) => str_starts_with($p['text'], 'Riwayat Alergi :'));
        $this->assertNotNull($alergiPara);
        $this->assertTrue($alergiPara['runs'][0]['bold']);
        $this->assertFalse($alergiPara['runs'][1]['bold']);

        // Slide 10: vertically centered headers, hanging-indent bullets, and inline bold labels
        $outSlide10Tbl = collect($outPreview['slides'][9]['elements'])->firstWhere('type', 'table');
        $this->assertSame('middle', $outSlide10Tbl['rows'][0][0]['valign']);
        $subjLines = $outSlide10Tbl['rows'][2][0]['lines'];
        $this->assertTrue($subjLines[0]['runs'][0]['bold']);
        $this->assertSame('KU :', $subjLines[0]['runs'][0]['text']);
        $this->assertSame('-', $subjLines[2]['list_marker']);
        $this->assertGreaterThan(0, $subjLines[2]['marker_width_pt']);
        $objLines = $outSlide10Tbl['rows'][2][1]['lines'];
        $this->assertTrue($objLines[0]['runs'][0]['bold']);
        $this->assertSame('Keadaan Umum :', $objLines[0]['runs'][0]['text']);
        $this->assertSame('•', $objLines[3]['list_marker']);
        $this->assertGreaterThan(0, $objLines[3]['indent_left_pt']);

        // Slide 6: sample preview renders Darah Lengkap/Kesan with '-' bullet & justify alignment
        $sampleOut = $this->tempDir.'/sample15.pptx';
        $svc->generateFromData($tpl, $sampleOut, $svc->buildSamplePlaceholders());
        $samplePreview = $svc->extractPreviewSlides($sampleOut);
        $s6Notes = $samplePreview['slides'][5]['elements'][2]['paragraphs'];
        $this->assertSame('-', $s6Notes[1]['list_marker']);
        $this->assertGreaterThan(0, $s6Notes[1]['indent_left_pt']);
        $lastKesanPara = end($s6Notes);
        $this->assertSame('-', $lastKesanPara['list_marker']);
        $this->assertSame('just', $lastKesanPara['align']);

        // Slide 12: vertically centered Assessment/Planning headers and gray diagnosis banner
        $outSlide12Tbl = collect($outPreview['slides'][11]['elements'])->firstWhere('type', 'table');
        $this->assertSame('middle', $outSlide12Tbl['rows'][0][0]['valign']);
        $this->assertSame('middle', $outSlide12Tbl['rows'][2][0]['valign']);
    }

    public function test_normalizes_and_sanitizes_custom_ppt_filenames(): void
    {
        /** @var PptGeneratorService $svc */
        $svc = app(PptGeneratorService::class);

        $this->assertSame(
            'Morning Report Tn Budi IGD',
            $svc->normalizeCustomFileBaseName('  Morning Report Tn Budi/IGD.pptx  ')
        );
        $this->assertSame(
            'Kasus Paru 100',
            $svc->normalizeCustomFileBaseName('Kasus   Paru: *?<>| 100%.PPTX.pptx')
        );
        $this->assertSame(
            'Morning Report Tn Budi IGD.pptx',
            $svc->sanitizeExportFileName('Morning Report Tn Budi\\IGD.pptx')
        );
        $this->assertNull($svc->normalizeCustomFileBaseName('   '));
        $this->assertNull($svc->normalizeCustomFileBaseName('...///:::.pptx'));
        $this->assertNull($svc->sanitizeExportFileName(null));
    }

    public function test_flattens_array_fields_in_morning_report_structured_json_without_type_error(): void
    {
        /** @var DefaultPptTemplateBuilder $builder */
        $builder = app(DefaultPptTemplateBuilder::class);
        /** @var PptGeneratorService $svc */
        $svc = app(PptGeneratorService::class);

        $tpl = $this->tempDir.'/complete14_arr.pptx';
        $builder->buildTemplateComplete15($tpl, 'RS Demo');

        $detail = new SoapDetail([
            'chief_complaint' => 'Lemas seluruh badan',
            'diagnosis' => 'DM Hiperglikemi',
            'therapy' => 'IV NaCl 0,9% 500ml',
            'morning_report_structured_json' => [
                'hpi' => ['Pasien mengeluh lemas sejak 3 hari.', 'Disertai sering BAK malam hari.'],
                'temporary_problem_list' => ['1. Hiperglikemia berat', '2. Hipokalemia'],
                'permanent_problem_list' => [
                    ['title' => 'DM Hiperglikemi', 'points' => ['GDS > 600', 'Penurunan BB']],
                    ['title' => 'ISK', 'points' => ['Bakteriuria']],
                ],
                'problem_id_subjective_1' => ['KU : Lemas', 'RPS : Sejak 3 hari'],
                'problem_id_objective_1' => ['Keadaan Umum : Lemah', 'TD : 105/79 mmHg'],
                'problem_id_subjective_2' => ['RPD : DM tidak terkontrol'],
                'problem_id_objective_2' => ['Kimia Darah : GDA > 600'],
                'dx_primary' => [
                    'name' => 'DM Hiperglikemi',
                    'pdx' => ['GDA serial', 'BGA'],
                    'ptx' => ['IV NaCl 0,9%'],
                ],
            ],
        ]);

        $record = new SoapRecord([
            'soap_code' => 'SOAP-ARRAY-01',
            'department' => 'IGD',
            'exam_date' => now(),
        ]);
        $record->setRelation('detail', $detail);

        $placeholders = $svc->buildPlaceholdersForSoap($record);

        $this->assertStringContainsString('Pasien mengeluh lemas sejak 3 hari.', $placeholders['hpi']);
        $this->assertStringContainsString('KU : Lemas', $placeholders['problem_id_subjective_1']);
        $this->assertStringContainsString('Keadaan Umum : Lemah', $placeholders['problem_id_objective_1']);
        $this->assertStringContainsString('RPD : DM tidak terkontrol', $placeholders['problem_id_subjective_2']);
        $this->assertSame("1. Hiperglikemia berat\n2. Hipokalemia", $placeholders['temporary_problem_list']);
        $this->assertSame("DM Hiperglikemi\n- GDS > 600\n- Penurunan BB\nISK\n- Bakteriuria", $placeholders['permanent_problem_list']);
        $this->assertSame('Kimia Darah : GDA > 600', $placeholders['problem_id_objective_2']);
        $this->assertSame('', $placeholders['temporary_problem_list_2']);
        $this->assertSame('', $placeholders['permanent_problem_list_2']);
        $this->assertSame("GDA serial\nBGA", $placeholders['dx_primary_pdx']);

        $out = $this->tempDir.'/out_array.pptx';
        $res = $svc->generateFromData($tpl, $out, $placeholders);
        $this->assertSame(15, $res['slide_count']);
        $this->assertValidPptxArchive($out, '-', 'DM Hiperglikemi', false);
    }

    public function test_formats_prose_and_checklist_physical_exam_into_ippa_and_aicd_template_and_populates_problem_lists(): void
    {
        /** @var DefaultPptTemplateBuilder $builder */
        $builder = app(DefaultPptTemplateBuilder::class);
        /** @var PptGeneratorService $svc */
        $svc = app(PptGeneratorService::class);

        $tpl = $this->tempDir.'/complete15_pe.pptx';
        $builder->buildTemplateComplete15($tpl, 'RS Demo');

        $detail = new SoapDetail([
            'chief_complaint' => 'Sesak napas berat',
            'general_condition' => 'Lemah',
            'gcs' => 'E4V5M6',
            'blood_pressure' => '120/70',
            'heart_rate' => '119',
            'respiratory_rate' => '22',
            'oxygen_saturation' => '97',
            'temperature' => '37',
            'exam_head_neck' => "Konjungtiva anemis (-), sklera ikterik (-), sianosis (-), dispnea (-)\nPembesaran kelenjar tiroid D/S (-/-), deviasi trakea (-)",
            'exam_thorax' => "Cor: Ictus cordis tidak tampak dan tidak teraba, batas jantung normal, S1/S2 tunggal, murmur (-), gallop (-)\nPulmo: Gerak dada simetris, retraksi intercostal (-), fremitus raba sama D/S, sonor +/+, vesikuler +/+, ronkhi -/-, wheezing -/-",
            'exam_abdomen' => 'Distensi (-), simetris (+), scar (-), bising usus (+) normal, undulasi (-), shifting dullness (-), massa (-), hepatomegaly (-), splenomegaly (-), nyeri tekan epigastrium (-)',
            'exam_extremities' => "Turgor kulit normal\nEkstremitas atas dan bawah akral hangat kering merah, CRT <2 detik, edema (-/-)",
            'temporary_problem_list' => "1. Sesak napas berat\n2. Takikardia (HR 119x/menit)",
            'permanent_problem_list' => "Observasi Dyspnea\n- Sesak napas berat sejak 5 hari\n- Takikardia",
        ]);

        $record = new SoapRecord([
            'soap_code' => 'SOAP-PE-01',
            'department' => 'IGD',
            'exam_date' => now(),
        ]);
        $record->setRelation('detail', $detail);

        $placeholders = $svc->buildPlaceholdersForSoap($record);

        // Slide 5: Kepala / Leher has A/I/C/D, Tiroid D/S, Deviasi trakea
        $this->assertSame(
            "•   A/I/C/D : -/-/-/-\n•   Pembesaran kelenjar tiroid D/S: -/-\n•   Deviasi trakea : -",
            $placeholders['exam_head_neck']
        );

        // Slide 5: Thorax Cor & Pulmo both have I, P, P, A
        $this->assertSame(
            "•   Cor\n"
            ."    ○   I : Ictus cordis tidak tampak\n"
            ."    ○   P : Ictus cordis tidak teraba\n"
            ."    ○   P : batas jantung normal\n"
            ."    ○   A : S1/S2 tunggal, murmur (-), gallop (-)\n"
            ."•   Pulmo\n"
            ."    ○   I : Gerak dada simetris, retraksi intercostal (-)\n"
            ."    ○   P : fremitus raba sama D/S\n"
            ."    ○   P : sonor +/+\n"
            .'    ○   A : vesikuler +/+, ronkhi -/-, wheezing -/-',
            $placeholders['exam_thorax']
        );

        // Slide 5: Abdomen has I, A, P, P
        $this->assertSame(
            "•   I : Distensi (-), simetris (+), scar (-)\n"
            ."•   A : bising usus (+) normal\n"
            ."•   P : undulasi (-), shifting dullness (-)\n"
            .'•   P : massa (-), hepatomegaly (-), splenomegaly (-), nyeri tekan epigastrium (-)',
            $placeholders['exam_abdomen']
        );

        // Slide 5: Ekstremitas splits atas and bawah cleanly
        $this->assertSame(
            "•   Turgor kulit normal\n"
            ."•   Ekstremitas atas: Akral hangat kering merah, CRT <2 detik, edema (-/-)\n"
            .'•   Ekstremitas bawah: Akral hangat kering merah, CRT <2 detik, edema (-/-)',
            $placeholders['exam_extremities']
        );

        // Slide 10 Objektif should NOT leak normal findings like Fremitus raba sama D/S or sonor +/+ or simetris (+)
        $this->assertStringNotContainsString('fremitus raba', strtolower($placeholders['problem_id_objective_1']));
        $this->assertStringNotContainsString('sonor', strtolower($placeholders['problem_id_objective_1']));
        $this->assertStringNotContainsString('simetris', strtolower($placeholders['problem_id_objective_1']));

        // Slide 10 Temporary & Permanent Problem Lists must appear in table cells
        $this->assertStringContainsString('1. Sesak napas berat', $placeholders['temporary_problem_list']);
        $this->assertStringContainsString('Observasi Dyspnea', $placeholders['permanent_problem_list']);

        $out = $this->tempDir.'/out_pe.pptx';
        $svc->generateFromData($tpl, $out, $placeholders);
        $preview = $svc->extractPreviewSlides($out);

        $slide10Tbl = collect($preview['slides'][9]['elements'])->firstWhere('type', 'table');
        $this->assertNotNull($slide10Tbl);
        $tempLines = array_map(fn ($l) => $l['text'], $slide10Tbl['rows'][2][2]['lines']);
        $permLines = array_map(fn ($l) => $l['text'], $slide10Tbl['rows'][2][3]['lines']);
        $this->assertStringContainsString('Sesak napas berat', implode("\n", $tempLines));
        $this->assertStringContainsString('Observasi Dyspnea', implode("\n", $permLines));
    }

    public function test_builds_and_renders_24_slide_pediatric_template_with_who_charts(): void
    {
        /** @var DefaultPptTemplateBuilder $builder */
        $builder = app(DefaultPptTemplateBuilder::class);
        /** @var PptGeneratorService $svc */
        $svc = app(PptGeneratorService::class);
        /** @var WhoGrowthChartService $who */
        $who = app(WhoGrowthChartService::class);

        $tpl = $this->tempDir.'/pediatric24.pptx';
        $builder->buildTemplatePediatric24($tpl, 'RSUD Dr. Soetomo');

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($tpl) === true);
        for ($i = 1; $i <= 24; $i++) {
            $this->assertNotFalse($zip->getFromName("ppt/slides/slide{$i}.xml"), "Slide {$i} missing in pediatric24 template");
        }
        $this->assertFalse($zip->getFromName('ppt/slides/slide25.xml'));
        $zip->close();

        // Verifikasi perhitungan WHO sesuai kasus screenshot (An. A.J.K, 7 bln 14 hr, L, BB 8.5, PB 70)
        $calc = $who->calculate('L', 0, 7, 14, 8.5, 70.0);
        $this->assertEqualsWithDelta(0.06, $calc['bb_u']['z'], 0.02);
        $this->assertSame('Normal', $calc['bb_u']['status']);
        $this->assertSame('PB/U', $calc['pb_u']['indicator']);
        $this->assertSame('Normal', $calc['pb_u']['status']);
        $this->assertSame('BB/PB', $calc['bb_pb']['indicator']);
        $this->assertSame('Gizi Baik', $calc['bb_pb']['status']);

        $charts = $who->renderChartImages($this->tempDir.'/who_charts', 'L', 0, 7, 14, 8.5, 70.0);
        foreach ($charts as $chartPath) {
            $this->assertFileExists($chartPath);
            $this->assertGreaterThan(1000, filesize($chartPath));
        }

        $relPath = 'test_ppt_samples/pediatric24_'.uniqid().'.pptx';
        Storage::disk('local')->put($relPath, (string) file_get_contents($tpl));
        try {
            $sample = $svc->previewTemplateWithSampleData(new PptTemplate([
                'file_path' => $relPath,
                'slide_count' => 24,
            ]));
            $this->assertCount(24, $sample['slides']);
            $this->assertStringContainsString('An. A.J.K', (string) json_encode($sample['slides'][0], JSON_UNESCAPED_SLASHES));
            $this->assertStringContainsString('BB 8,5 kg / PB 70 cm', (string) json_encode($sample['slides'][12], JSON_UNESCAPED_SLASHES));
            $this->assertStringContainsString('Gastroenteritis Akut', (string) json_encode($sample['slides'][20], JSON_UNESCAPED_SLASHES));
        } finally {
            Storage::disk('local')->delete($relPath);
        }
    }
}
