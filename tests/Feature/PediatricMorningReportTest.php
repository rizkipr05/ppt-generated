<?php

namespace Tests\Feature;

use App\Models\PptTemplate;
use App\Models\SoapRecord;
use App\Models\User;
use App\Services\OcrExtractionService;
use App\Services\WhoGrowthChartService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class PediatricMorningReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_who_growth_calculator_matches_reference_case_and_age_bands(): void
    {
        /** @var WhoGrowthChartService $who */
        $who = app(WhoGrowthChartService::class);

        // Referensi dari screenshot: An. A.J.K / 7 bulan 14 hari / Laki-laki / BB 8,5 kg / PB 70 cm
        $boy7m = $who->calculate('L', 0, 7, 14, 8.5, 70.0);
        $this->assertSame('Laki-laki', $boy7m['gender_label']);
        $this->assertSame('BB/U', $boy7m['bb_u']['indicator']);
        $this->assertEqualsWithDelta(0.06, $boy7m['bb_u']['z'], 0.02);
        $this->assertSame('-2 SD < Z < + 2 SD', $boy7m['bb_u']['range']);
        $this->assertSame('Normal', $boy7m['bb_u']['status']);

        $this->assertSame('PB/U', $boy7m['pb_u']['indicator']);
        $this->assertEqualsWithDelta(0.08, $boy7m['pb_u']['z'], 0.02);
        $this->assertSame('-2 SD < Z < + 2 SD', $boy7m['pb_u']['range']);
        $this->assertSame('Normal', $boy7m['pb_u']['status']);

        $this->assertSame('BB/PB', $boy7m['bb_pb']['indicator']);
        $this->assertEqualsWithDelta(0.11, $boy7m['bb_pb']['z'], 0.02);
        $this->assertSame('-2 SD < Z < + 2 SD', $boy7m['bb_pb']['range']);
        $this->assertSame('Gizi Baik', $boy7m['bb_pb']['status']);

        // Anak > 2 tahun menggunakan indikator TB/U & BB/TB
        $girl3y = $who->calculate('P', 3, 0, 0, 14.0, 95.0);
        $this->assertSame('Perempuan', $girl3y['gender_label']);
        $this->assertSame('TB/U', $girl3y['pb_u']['indicator']);
        $this->assertSame('BB/TB', $girl3y['bb_pb']['indicator']);
        $this->assertNotNull($girl3y['bb_u']['z']);
        $this->assertNotNull($girl3y['pb_u']['z']);
        $this->assertNotNull($girl3y['bb_pb']['z']);

        // Anak > 5 tahun menggunakan indikator IMT/U untuk grafik ke-3 (WHO 2007)
        $boy7y = $who->calculate('L', 7, 0, 0, 23.0, 122.0);
        $this->assertSame('TB/U', $boy7y['pb_u']['indicator']);
        $this->assertSame('IMT/U', $boy7y['bb_pb']['indicator']);
        $this->assertNotNull($boy7y['bb_u']['z']);
        $this->assertNotNull($boy7y['pb_u']['z']);
        $this->assertNotNull($boy7y['bb_pb']['z']);
    }

    public function test_doctor_can_submit_pediatric_soap_and_generate_exact_24_slide_pptx(): void
    {
        $this->seed();

        $doctor = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();
        $template24 = PptTemplate::query()->where('slide_count', 24)->firstOrFail();

        $this->actingAs($doctor);

        $response = $this->post(route('doctor.soap.store'), [
            'patient_mode' => 'new',
            'new_patient_name' => 'An. A.J.K',
            'new_patient_dob' => '2026-04-28',
            'new_patient_mrn' => 'RM-PED-20260714',
            'new_patient_gender' => 'L',
            'new_patient_address' => 'KAPAS LOR 2 NO.27.',
            'exam_date' => '2026-12-12',
            'department' => 'IGD dan SERUNI',
            'preferred_ppt_template_id' => $template24->id,
            'input_method' => 'manual',
            'action' => 'process_ai',
            'anamnesis_type' => 'Heteroanamnesis (Ibu Kandung)',
            'chief_complaint' => 'Diare cair berulang disertai demam dan muntah',
            'past_medical_history' => 'Riwayat Kejang (-), Asma (-)',
            'hospitalization_history' => 'Riwayat opname : (-)',
            'family_history' => 'Keluarga tidak memiliki keluhan serupa',
            'allergy_history' => 'Riwayat alergi : (-)',
            'general_condition' => 'Tampak lemas',
            'gcs' => '4-5-6',
            'temperature' => '38,6',
            'heart_rate' => '130',
            'respiratory_rate' => '35',
            'oxygen_saturation' => '98% free air',
            'blood_pressure' => '90/60',
            'exam_head_neck' => 'Mata tampak cekung (+/+)',
            'exam_thorax' => 'Cor S1S2 tunggal, Pulmo vesikuler (+/+)',
            'exam_abdomen' => 'Turgor kulit kembali >2 detik',
            'exam_extremities' => 'CRT > 2 detik, Edema (-/-)',
            'cxr_findings' => 'Kesan : Cor dan Pulmo tak tampak kelainan',
            'diagnosis' => 'GEA + dehidrasi berat',
            'secondary_diagnoses' => "Hipokalemi (3,1)\nBakteriuria susp ISK",
            'complication_diagnoses' => 'Ekskoriasi OUE',
            'morning_report_structured' => [
                'lab_blood_impression' => 'Hipokalemia ringan dan leukositosis relatif.',
                'lab_urine_impression' => 'Piuria dan bakteriuria bermakna.',
                'pediatric' => [
                    'case_title' => 'Kasus 1',
                    'age_years' => '0',
                    'age_months' => '7',
                    'age_days' => '14',
                    'mother_name' => 'Ny. S.M',
                    'mother_age' => '36 tahun',
                    'mother_education' => 'SMP',
                    'mother_occupation' => 'IRT',
                    'father_name' => 'Tn. R',
                    'father_age' => '36 tahun',
                    'father_education' => 'SMP',
                    'father_occupation' => 'Teknisi AC',
                    'hpi_part_1' => "Pasien rujukan puskesmas dengan diare cair berulang.\nMuntah 4x sebelum ke RS.",
                    'hpi_part_2' => "Ibu mengatakan popok cenderung kering.\nRiwayat berpergian disangkal.",
                    'immunization_history' => 'Hb 0, BCG, Polio 1,2,3,4, Pentabio 1,2,3, PCV 1,2.',
                    'prenatal_history' => 'Anak kedua, kontrol rutin ke bidan.',
                    'natal_history' => 'Lahir secara SC a/i BSC, BBL 3300 g, PBL 49 cm.',
                    'neonatal_history' => 'Rawat gabung dengan ibu, NICU (-).',
                    'feeding_asi' => 'Eksklusif sampai usia 6 bulan.',
                    'feeding_sufor' => 'Mulai susu formula usia 6 bulan.',
                    'feeding_mpasi' => 'Bubur lembut sejak usia 6 bulan.',
                    'feeding_family' => 'Belum makan makanan keluarga.',
                    'dev_gross_motor' => 'Tengkurap 4 bulan, duduk dibantu.',
                    'dev_fine_motor' => 'Meraih benda.',
                    'dev_speech' => 'Mengoceh suku kata.',
                    'dev_social' => 'Tersenyum sosial.',
                    'igd_hr_auscultation' => '130 x/menit, reguler',
                    'ward_name' => 'SERUNI',
                    'ward_general_condition' => 'Tampak lemas membaik',
                    'ward_gcs' => '4-5-6',
                    'ward_illness_severity' => 'Sakit sedang',
                    'ward_bp' => '90/60 mmHg',
                    'ward_temp' => '36,9 °C',
                    'ward_hr' => '126 x/menit',
                    'ward_rr' => '38 x/menit',
                    'ward_spo2' => '98% free air',
                    'weight_kg' => '8.5',
                    'height_cm' => '70',
                    'head_circumference_cm' => '45',
                    'muac_cm' => '17',
                    'ward_exam_head_neck' => 'Mata cowong (-/-)',
                    'ward_exam_thorax' => 'Cor/Pulmo dalam batas normal',
                    'ward_exam_abdomen' => 'Turgor <2 detik',
                    'ward_exam_extremities' => 'Akral hangat, CRT <2 detik',
                    'ward_exam_genitalia' => 'Terpasang kateter urine, ekskoriasi OUE',
                    'ward_exam_genitalia_detail' => 'Kemerahan ringan sekitar meatus uretra eksterna.',
                    'lab_blood_impression_numbered' => "1. Eosinofil 0,2% — rendah\n2. K+ 3,1 mmol/L — hipokalemia",
                    'lab_urine_impression_1' => '1. Warna urine kuning tua keruh',
                    'lab_urine_impression_2' => '1. Leukosit sedimen >50/LPB',
                    'urine_collection_method' => 'Diambil melalui kateter urin',
                    'problem_list' => "GEA dengan dehidrasi berat\nHipokalemi\nBakteriuria susp. ISK\nEkskoriasi OUE",
                    'plans' => [
                        [
                            'no' => '1',
                            'problem' => 'GEA + Dehidrasi Berat',
                            'diagnostic' => 'DL, Elektrolit',
                            'therapy' => 'Rehidrasi IV RL, Zinc 20 mg',
                            'monitoring' => 'Keluhan, TTV, diuresis',
                            'education' => 'Lanjutkan ASI/MPASI',
                        ],
                        [
                            'no' => '2',
                            'problem' => 'Hipokalemi (3,1)',
                            'diagnostic' => 'Cek elektrolit ulang',
                            'therapy' => 'Koreksi KCl drip',
                            'monitoring' => 'Kadar kalium serum',
                            'education' => 'Asupan kalium adekuat',
                        ],
                        [
                            'no' => '3',
                            'problem' => 'Bakteriuria susp. ISK',
                            'diagnostic' => 'Kultur urine steril',
                            'therapy' => 'Antibiotik empiris IV',
                            'monitoring' => 'Suhu tubuh, urine',
                            'education' => 'Jaga higienitas popok',
                        ],
                        [
                            'no' => '4',
                            'problem' => 'Ekskoriasi OUE',
                            'diagnostic' => 'Evaluasi lokal OUE',
                            'therapy' => 'Kompres NaCl 0,9%',
                            'monitoring' => 'Perbaikan kemerahan',
                            'education' => 'Ganti popok berkala',
                        ],
                    ],
                ],
            ],
        ]);

        $soap = SoapRecord::query()->latest('id')->firstOrFail();
        $response->assertRedirect(route('doctor.soap.review', $soap));

        $this->assertSame('2026-04-28', $soap->patient->date_of_birth?->format('Y-m-d'));
        $savedPed = $soap->detail->morning_report_structured_json['pediatric'] ?? [];
        $this->assertSame('8.5', $savedPed['weight_kg'] ?? null);
        $this->assertSame('70', $savedPed['height_cm'] ?? null);
        $this->assertCount(4, $savedPed['plans'] ?? []);

        // Halaman review menampilkan ringkasan antropometri Pediatri
        $this->get(route('doctor.soap.review', $soap))
            ->assertStatus(200)
            ->assertSee('Antropometri:')
            ->assertSee('BB 8.5 kg, PB 70 cm');

        // Halaman edit memuat kembali nilai pediatric
        $this->get(route('doctor.soap.edit', $soap))
            ->assertStatus(200)
            ->assertSee('An. A.J.K')
            ->assertSee('Kalkulator Kurva Pertumbuhan WHO');

        // Setujui (Approve) terlebih dahulu sebelum mengekspor PPT
        $this->post(route('doctor.soap.review.approve', $soap), [
            'ai_generated_narrative' => $soap->ai_generated_narrative,
            'notes' => 'Disetujui untuk presentasi Pediatri 24 slide.',
        ])->assertRedirect(route('doctor.soap.review', $soap));

        // Generate PPT 24 slide dan verifikasi isi slide & chart WHO tersemat
        $this->post(route('doctor.soap.generate-ppt', $soap), [
            'ppt_template_id' => $template24->id,
        ])->assertRedirect(route('doctor.soap.review', $soap));

        $soap->refresh();
        $export = $soap->latestPptExport;
        $this->assertNotNull($export);
        $this->assertSame(24, $export->slide_count);

        $pptxPath = Storage::disk('local')->path($export->file_path);
        $this->assertFileExists($pptxPath);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($pptxPath) === true);
        for ($i = 1; $i <= 24; $i++) {
            $this->assertNotFalse($zip->getFromName("ppt/slides/slide{$i}.xml"));
        }
        $slide1 = (string) $zip->getFromName('ppt/slides/slide1.xml');
        $slide13 = (string) $zip->getFromName('ppt/slides/slide13.xml');
        $slide21 = (string) $zip->getFromName('ppt/slides/slide21.xml');
        $slide24 = (string) $zip->getFromName('ppt/slides/slide24.xml');
        $mediaFiles = [];
        for ($idx = 0; $idx < $zip->numFiles; $idx++) {
            $name = $zip->getNameIndex($idx);
            if (str_starts_with($name, 'ppt/media/')) {
                $mediaFiles[] = $name;
            }
        }
        $zip->close();

        $this->assertStringContainsString('An. A.J.K', $slide1);
        $this->assertStringContainsString('Ny. S.M', $slide1);
        $this->assertStringContainsString('7 bulan 14 hari', $slide13);
        $this->assertStringContainsString('Normal', $slide13);
        $this->assertStringContainsString('GEA + dehidrasi berat', $slide21);
        $this->assertStringContainsString('Ekskoriasi OUE', $slide24);
        $this->assertGreaterThanOrEqual(3, count($mediaFiles), 'Expected 3 rendered WHO PNG growth charts embedded inside PPTX media.');
    }

    public function test_missing_pediatric_template_is_auto_synced_on_existing_database(): void
    {
        $this->seed();

        PptTemplate::query()
            ->where('file_path', 'ppt_templates/morning-report-pediatri-24.pptx')
            ->forceDelete();

        $template1 = PptTemplate::query()
            ->where('file_path', 'ppt_templates/contoh-lengkap-morning-report-15.pptx')
            ->firstOrFail();
        $template1->update(['name' => 'Template Custom RS']);

        $this->assertSame(1, PptTemplate::query()->count());

        $doctor = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();
        $this->actingAs($doctor)
            ->get(route('doctor.soap.create'))
            ->assertStatus(200)
            ->assertSee('Template Custom RS')
            ->assertSee('Template 2 — Morning Report Pediatri (24 Slide)');

        $this->assertSame(2, PptTemplate::query()->count());
        $this->assertTrue((bool) $template1->fresh()->is_active);
    }

    public function test_pediatric_merged_rps_auto_splits_across_slides_and_pmh_allergy_is_unified(): void
    {
        $this->seed();

        $doctor = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();
        $template24 = PptTemplate::query()->where('slide_count', 24)->firstOrFail();

        $this->actingAs($doctor)
            ->get(route('doctor.soap.create', ['template_id' => $template24->id]))
            ->assertStatus(200)
            ->assertSee('Catatan RPS')
            ->assertSee('Riwayat Penyakit Dahulu / Alergi (Slide 4)')
            ->assertSee('Pemeriksaan Fisik Pasien (Slide 12)')
            ->assertSee('Catatan Tenaga Medis (Bukan AI)')
            ->assertSee('name="physical_exam_image"', false)
            ->assertDontSee('RPS Bagian 1')
            ->assertDontSee('RPS Bagian 2')
            ->assertDontSee('HR Auskultasi IGD');

        $longRps = implode("\n", [
            'Pasien datang ke IGD diantar ibu dengan keluhan BAB cair sejak 4 jam SMRS sebanyak 7 kali, lendir (+), ampas (+), darah (-).',
            'Keluhan disertai demam sejak pagi hari di rumah (4 jam SMRS), suhu belum diukur di rumah, di IGD suhu terukur 39,5°C.',
            'Riwayat kejang selama demam disangkal oleh orang tua pasien.',
            'Pasien mengalami muntah sebanyak 3 kali berupa cairan berwarna putih menyerupai susu tanpa lendir maupun darah.',
            'Riwayat konsumsi makanan baru maupun pergantian susu formula dalam waktu dekat disangkal.',
            'Ibu pasien menyatakan pasien mulai tampak lemas sejak pukul 09.00 dan semakin lemas menjelang berangkat ke IGD.',
            'Nafsu makan dan minum mengalami penurunan karena pasien rewel dan sering muntah.',
            'Frekuensi dan volume BAK menurun terlihat dari popok terasa lebih ringan dari biasanya.',
            'Keluhan penyerta batuk, pilek, sesak napas, keluar sekret telinga, dan ruam kulit disangkal.',
        ]);

        $mergedPmhAllergy = "tidak ada\nRiwayat alergi makanan dan obat-obatan disangkal.";
        $physicalExamPhoto = UploadedFile::fake()->image('pf_pasien.png', 640, 480);

        $this->post(route('doctor.soap.store'), [
            'patient_mode' => 'new',
            'new_patient_name' => 'An. Uji Merged',
            'new_patient_dob' => '2026-04-28',
            'new_patient_mrn' => 'RM-PED-MERGED',
            'new_patient_gender' => 'L',
            'exam_date' => '2026-12-12',
            'department' => 'IGD dan SERUNI',
            'preferred_ppt_template_id' => $template24->id,
            'input_method' => 'manual',
            'action' => 'process_ai',
            'chief_complaint' => 'Diare cair berulang',
            'history_of_present_illness' => $longRps,
            'past_medical_history' => $mergedPmhAllergy,
            'allergy_history' => '',
            'medication_history' => 'riw obat puyer 1x smrs blm membaik',
            'family_history' => 'kel tdk ada keluhan serupa',
            'hospitalization_history' => 'mrs (-) op (-)',
            'heart_rate' => '180',
            'temperature' => '39,5',
            'lab_blood' => "Eosinofil 0.2 (L)\nGlukosa Darah Acak 151 (H)",
            'lab_urine' => "Warna kuning tua keruh\nProtein urine 2+\nBakteri 5179.3 (H)",
            'physical_exam_image' => $physicalExamPhoto,
            'diagnosis' => 'Gastroenteritis Akut',
            'secondary_diagnoses' => "Bakteriuria susp. ISK\nHiponatremia",
            'complication_diagnoses' => 'Dehidrasi Berat',
            'morning_report_structured' => [
                'pediatric' => [
                    'case_title' => 'Kasus 1',
                    'weight_kg' => '8.5',
                    'height_cm' => '70',
                    'immunization_history' => 'hanya imunisasi hep B saat lahir',
                    'natal_history' => 'lahir sc a/i bsc dgn bbl 3000 g pbl 50 cm',
                    'patient_physical_exam_note' => 'Tampak ruam kemerahan lokal di area perineum, catatan manual tenaga medis.',
                ],
            ],
        ]);

        $soap = SoapRecord::query()->latest('id')->firstOrFail();

        $this->post(route('doctor.soap.review.approve', $soap), [
            'ai_generated_narrative' => $soap->ai_generated_narrative,
            'notes' => 'Disetujui.',
        ])->assertRedirect(route('doctor.soap.review', $soap));

        $this->post(route('doctor.soap.generate-ppt', $soap), [
            'ppt_template_id' => $template24->id,
        ])->assertRedirect(route('doctor.soap.review', $soap));

        $soap->refresh();
        $pptxPath = Storage::disk('local')->path($soap->latestPptExport->file_path);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($pptxPath) === true);
        $slide2 = (string) $zip->getFromName('ppt/slides/slide2.xml');
        $slide3 = (string) $zip->getFromName('ppt/slides/slide3.xml');
        $slide4 = (string) $zip->getFromName('ppt/slides/slide4.xml');
        $slide5 = (string) $zip->getFromName('ppt/slides/slide5.xml');
        $slide6 = (string) $zip->getFromName('ppt/slides/slide6.xml');
        $slide9 = (string) $zip->getFromName('ppt/slides/slide9.xml');
        $slide12 = (string) $zip->getFromName('ppt/slides/slide12.xml');
        $slide16 = (string) $zip->getFromName('ppt/slides/slide16.xml');
        $slide17 = (string) $zip->getFromName('ppt/slides/slide17.xml');
        $slide18 = (string) $zip->getFromName('ppt/slides/slide18.xml');
        $slide21 = (string) $zip->getFromName('ppt/slides/slide21.xml');
        $zip->close();

        // Item 8: Keluhan utama on Slide 2 below Subjektif - Anamnesis, NOT repeated on Slide 3
        $this->assertStringContainsString('Subjektif - Anamnesis', $slide2);
        $this->assertStringContainsString('Keluhan Utama: Diare cair berulang', $slide2);
        $this->assertStringContainsString('cair sejak 4 jam SMRS', $slide2);
        $this->assertStringNotContainsString('Keluhan Utama:', $slide3);
        $this->assertStringContainsString('popok terasa lebih ringan', $slide3);

        // Item 5: Riwayat fields polished cleanly into formal template Indonesian
        $this->assertStringContainsString('Riwayat keluhan serupa sebelumnya disangkal.', $slide4);
        $this->assertStringContainsString('Riwayat alergi makanan dan obat-obatan disangkal.', $slide4);
        $this->assertSame(1, substr_count($slide4, 'Riwayat alergi makanan dan obat-obatan disangkal.'));
        $this->assertStringContainsString('Riwayat obat puyer 1 kali SMRS belum membaik.', $slide4);
        $this->assertStringContainsString('Keluarga tidak ada keluhan serupa.', $slide4);
        $this->assertStringContainsString('Riwayat menjalani rawat inap (MRS) disangkal.', $slide5);
        $this->assertStringContainsString('sectio caesarea (SC)', $slide6);

        // Item 7: Single HR line on Slide 9 (no separate Nadi + Hr)
        $this->assertStringContainsString('HR : 180 x/menit', $slide9);
        $this->assertStringNotContainsString('Nadi :', $slide9);

        // Item 4: Slide 12 Pemeriksaan Fisik Pasien manual note + embedded picture
        $this->assertStringContainsString('Pemeriksaan Fisik Pasien', $slide12);
        $this->assertStringContainsString('Tampak ruam kemerahan lokal di area perineum, catatan manual tenaga medis.', $slide12);
        $this->assertStringContainsString('<p:pic>', $slide12);

        // Item 3: Lab DL & UL numbered per-parameter explanations on Slides 16-18
        $this->assertStringContainsString('Eosinopenia relatif.', $slide16);
        $this->assertStringContainsString('Hiperglikemia.', $slide16);
        $this->assertStringContainsString('Proteinuria.', $slide17);
        $this->assertStringContainsString('Bakteriuria', $slide18);

        // Item 6: Assessment Diagnosis Utama, Penyerta, Komplikasi all rendered on Slide 21
        $this->assertStringContainsString('Gastroenteritis Akut', $slide21);
        $this->assertStringContainsString('Bakteriuria susp. ISK; Hiponatremia', $slide21);
        $this->assertStringContainsString('Dehidrasi Berat', $slide21);
    }

    public function test_pediatric_ai_assessment_generates_secondary_and_complication_diagnoses_and_exam_extraction_explains_each_lab(): void
    {
        $this->seed();

        $doctor = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();
        $this->actingAs($doctor);

        $assessmentRes = $this->postJson(route('doctor.soap.generate-assessment'), [
            'chief_complaint' => 'BAB cair 7x disertai muntah dan tampak lemas',
            'exam_head_neck' => 'Mata tampak cowong (+/+)',
            'exam_extremities' => 'CRT > 2 detik',
            'lab_blood' => "Eosinofil 0.2 (L)\nKalium 2.8 (L)",
            'lab_urine' => "Protein urine 2+\nBakteri 5179.3 (H)",
        ]);

        $assessmentRes->assertOk()
            ->assertJsonPath('ok', true);

        $ap = $assessmentRes->json('assessment_planning');
        $this->assertNotEmpty($ap['diagnosis'] ?? '');
        $this->assertNotEmpty($ap['secondary_diagnoses'] ?? '');
        $this->assertNotEmpty($ap['complication_diagnoses'] ?? '');

        $ocr = app(OcrExtractionService::class);
        $bloodEnriched = $ocr->enrichNumberedLabExplanations('lab_blood', [
            'lab_blood' => "Eosinofil 0.2 (L)\nNeutrofil 66.6 (H)",
            'lab_chemistry_summary' => 'Natrium 155 (H)',
        ]);
        $this->assertStringContainsString('1. Eosinofil 0.2 — rendah:', $bloodEnriched['lab_blood_impression_numbered']);
        $this->assertStringContainsString('3. Natrium 155 — tinggi: Hipernatremia.', $bloodEnriched['lab_blood_impression_numbered']);

        $urineEnriched = $ocr->enrichNumberedLabExplanations('lab_urine', [
            'lab_urine' => "Warna kuning tua keruh\nBerat jenis 1.036 (H)\nProtein 2+\nEritrosit 1+\nSilinder 32.2 (H)\nBakteri 5179.3 (H)",
        ]);
        $this->assertStringContainsString('Proteinuria.', $urineEnriched['lab_urine_impression_1']);
        $this->assertStringContainsString('Silindruria.', $urineEnriched['lab_urine_impression_2']);
        $this->assertStringContainsString('Bakteriuria', $urineEnriched['lab_urine_impression_2']);
    }

    public function test_pediatric_chat_note_template_renders_and_parses_all_24_slide_fields(): void
    {
        $this->seed();

        $doctor = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();
        $template24 = PptTemplate::query()->where('slide_count', 24)->firstOrFail();

        $this->actingAs($doctor)
            ->get(route('doctor.soap.create', ['template_id' => $template24->id, 'method' => 'notes']))
            ->assertStatus(200)
            ->assertSee('Template Chat Pediatri Lengkap (24 Slide)')
            ->assertSee('Singkat Bebas Pediatri (WA)');

        $chatNote = <<<'NOTE'
Anamnesis Pediatri 12/12/2026
1. Nama Anak: An. A.J.K
2. Tgl Lahir: 2026-04-28
3. No RM: RM-2026-0714
4. Jenis Kelamin: Laki-laki
5. Alamat: KAPAS LOR 2 NO.27.
6. Ruangan: IGD dan SERUNI
7. Jenis Anamnesis: Heteroanamnesis (Ibu & ayah pasien)
8. Ibu: Ny. S.M | Usia: 36 tahun | Pendidikan: SMP | Pekerjaan: IRT
Ayah: Tn. R | Usia: 36 tahun | Pendidikan: SMP | Pekerjaan: Teknisi AC
9. Keluhan Utama: BAB cair berulang
10. Riwayat Penyakit Sekarang:
- Pasien datang dengan BAB cair 7x sejak 4 jam SMRS.
- Disertai muntah 4x dan demam 2 hari SMRS.
11. RPD / Alergi:
- Riwayat kejang (-), asma (-)
- Riwayat alergi makanan dan obat-obatan disangkal.
15. Riwayat Imunisasi: Hb 0 saat lahir.
19. Riwayat Pemberian Makan:
- ASI: Eksklusif sampai usia 6 bulan.
- SUFOR: Susu formula sejak 6 bulan.
23. Pemeriksaan Fisik Ruangan (SERUNI) & Antropometri
- BB: 8.5 kg | PB: 70 cm | LK: 45 cm | LILA: 17 cm
- KU Ruangan: Baik | Keadaan Sakit: Sedang
- GCS Ruangan: Compos Mentis pGCS E4V5M6 (15)
- Pemeriksaan Fisik Pasien: Tampak kemerahan ringan pada sekitar meatus uretra eksterna.
24. Problem List:
- BAB cair berulang
- Dehidrasi berat
25. Assessment:
- Dx Utama: Gastroenteritis Akut
- Dx Penyerta: Hipokalemi; Bakteriuria susp. ISK
- Dx Komplikasi: Dehidrasi Berat
NOTE;

        $res = $this->postJson(route('doctor.soap.parse-notes'), [
            'raw_notes' => $chatNote,
        ]);

        $res->assertOk()->assertJsonPath('ok', true);
        $fields = $res->json('fields');

        $this->assertSame('An. A.J.K', $fields['patient_name']);
        $this->assertSame('2026-04-28', $fields['dob']);
        $this->assertSame('L', $fields['gender']);
        $this->assertStringContainsString('BAB cair 7x', $fields['history_of_present_illness']);
        $this->assertStringContainsString('alergi makanan', $fields['past_medical_history']);
        $this->assertSame('Ny. S.M', $fields['pediatric']['mother_name']);
        $this->assertSame('Tn. R', $fields['pediatric']['father_name']);
        $this->assertSame('8.5', $fields['pediatric']['weight_kg']);
        $this->assertSame('70', $fields['pediatric']['height_cm']);
        $this->assertSame('SERUNI', $fields['pediatric']['ward_name']);
        $this->assertSame('Tampak kemerahan ringan pada sekitar meatus uretra eksterna.', $fields['pediatric']['patient_physical_exam_note']);
        $this->assertSame('Gastroenteritis Akut', $fields['diagnosis']);
        $this->assertSame('Hipokalemi; Bakteriuria susp. ISK', $fields['secondary_diagnoses']);
        $this->assertSame('Dehidrasi Berat', $fields['complication_diagnoses']);
    }
}
