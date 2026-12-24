<?php

namespace Tests\Feature;

use App\Models\Patient;
use App\Models\PptTemplate;
use App\Models\SoapRecord;
use App\Models\User;
use App\Services\SystemSettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SmokeRoutesTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_page_and_role_based_admin_and_doctor_routes_with_two_templates(): void
    {
        $this->seed();

        $this->get('/login')->assertStatus(200);

        // Login sebagai Admin
        $this->post('/login', [
            'email' => 'admin@rs-demo.local',
            'password' => 'Admin123!',
        ])->assertRedirect(route('admin.dashboard'));

        // Pastikan halaman Data Dokter sudah dihilangkan (404)
        $this->get('/admin/doctors')->assertStatus(404);

        foreach ([
            '/admin/dashboard',
            '/admin/users',
            '/admin/patients',
            '/admin/soap-records',
            '/admin/ppt-templates',
            '/admin/ai-settings',
            '/admin/reports',
            '/admin/system-settings',
        ] as $adminRoute) {
            $this->get($adminRoute)->assertStatus(200);
        }

        $this->get('/admin/ppt-templates')
            ->assertStatus(200)
            ->assertDontSee('Upload Template PPTX Baru')
            ->assertDontSee('Referensi Placeholder Resmi');

        // Pastikan 2 template default (24 slide Pediatri & 15 slide Umum/IPD) tersedia dan preview contohnya berfungsi
        $templates = PptTemplate::query()->orderByDesc('slide_count')->get();
        $this->assertCount(2, $templates);
        $this->assertSame([24, 15], $templates->pluck('slide_count')->all());

        foreach ($templates as $tpl) {
            $previewRes = $this->get(route('files.ppt-templates.preview', $tpl))
                ->assertStatus(200);

            if ($tpl->slide_count === 24) {
                $previewRes->assertSee('Kasus 1')
                    ->assertSee('An. A.J.K')
                    ->assertSee('Antropometri');
            } else {
                $previewRes->assertSee('Identitas Pasien')
                    ->assertSee('DM Hiperglikemi')
                    ->assertSee('Pemeriksaan CXR IGD');
            }

            $this->get(route('files.ppt-templates.preview', ['pptTemplate' => $tpl, 'raw' => 1]))
                ->assertStatus(200)
                ->assertSee('Placeholder Asli');
        }

        // Dokter tidak boleh mengakses admin dashboard
        $this->post('/logout')->assertRedirect(route('login'));
        $this->post('/login', [
            'email' => 'dr.andi@rs-demo.local',
            'password' => 'Dokter123!',
        ])->assertRedirect(route('doctor.dashboard'));

        $this->get('/admin/dashboard')->assertStatus(403);

        foreach ([
            '/dokter/dashboard',
            '/dokter/soap',
            '/dokter/soap/create',
            '/dokter/profile',
        ] as $doctorRoute) {
            $this->get($doctorRoute)->assertStatus(200);
        }

        // Halaman template terpisah dokter & daftar placeholder otomatis sudah dihapus
        $this->get('/dokter/ppt-templates')->assertStatus(404);

        // Langkah 1 di Buat SOAP menampilkan Template 1 (15 Slide) dan Template 2 (24 Slide Pediatri)
        $this->get('/dokter/soap/create')
            ->assertStatus(200)
            ->assertSee('Pilihan Template Morning Report Tersedia')
            ->assertSee('Template 1')
            ->assertSee('Template 2')
            ->assertDontSee('Daftar Placeholder Otomatis')
            ->assertDontSee('Input Manual SOAP');

        // Langkah 2 di Buat SOAP membuka form input setelah memilih Template 1 (15 Slide)
        $template1 = $templates->firstWhere('slide_count', 15);
        $template2 = $templates->firstWhere('slide_count', 24);
        $this->get('/dokter/soap/create?template_id='.$template1->id)
            ->assertStatus(200)
            ->assertSee('Input Manual SOAP')
            ->assertDontSee('Daftar Placeholder Otomatis');

        $this->get('/dokter/soap/create?template_id='.$template2->id)
            ->assertStatus(200)
            ->assertSee('Input Manual SOAP')
            ->assertSee('Kalkulator Kurva Pertumbuhan WHO');

        // Halaman Buat SOAP menampilkan Input Manual SOAP dan Tempel Catatan HP, tanpa tab Upload Foto (OCR)
        $this->get('/dokter/soap/create?template_id='.$template1->id)
            ->assertStatus(200)
            ->assertSee('Input Manual SOAP')
            ->assertSee('Tempel Catatan HP')
            ->assertDontSee('Upload Foto Catatan SOAP')
            ->assertDontSee('soap_documents[]')
            ->assertDontSee("setTab('ocr')", false);

        // PDF harus ditolak oleh validasi upload foto SOAP
        $rejectedPdf = UploadedFile::fake()->create('formulir_soap.pdf', 12, 'application/pdf');
        $this->post(route('doctor.soap.upload-generate'), [
            'soap_documents' => [$rejectedPdf],
            'preferred_ppt_template_id' => $template1->id,
        ])->assertSessionHasErrors('soap_documents.0');

        // Ekstrak multi-foto ke form (Menu Edit Form) harus menerima banyak foto dan menolak PDF
        $photo1 = UploadedFile::fake()->image('soap_page_1.jpg', 800, 1200);
        $photo2 = UploadedFile::fake()->image('soap_page_2.png', 800, 1200);
        $this->postJson(route('doctor.soap.extract-ocr'), [
            'soap_documents' => [$rejectedPdf],
        ])->assertStatus(422);

        $extractResponse = $this->postJson(route('doctor.soap.extract-ocr'), [
            'soap_documents' => [$photo1, $photo2],
        ]);
        $extractResponse->assertStatus(200)
            ->assertJsonPath('ok', true)
            ->assertJsonCount(2, 'attachments');

        // Upload banyak foto SOAP + gambar pemeriksaan langsung memproses dan menyimpan semua lampiran
        $ekgPhoto = UploadedFile::fake()->image('ekg.png', 600, 400);
        $clinicalPhoto = UploadedFile::fake()->image('usg.jpg', 600, 400);
        $uploadResponse = $this->post(route('doctor.soap.upload-generate'), [
            'soap_documents' => [
                UploadedFile::fake()->image('soap_1.jpg', 800, 1200),
                UploadedFile::fake()->image('soap_2.png', 800, 1200),
            ],
            'ekg_image' => $ekgPhoto,
            'clinical_images' => [$clinicalPhoto],
            'preferred_ppt_template_id' => $template1->id,
        ]);
        $ocrSoap = SoapRecord::query()->latest('id')->firstOrFail();
        $uploadResponse->assertRedirect(route('doctor.soap.review', $ocrSoap));
        $this->assertSame(SoapRecord::INPUT_OCR, $ocrSoap->input_method);
        $this->assertSame($template1->id, $ocrSoap->preferred_ppt_template_id);
        $this->assertSame(4, $ocrSoap->attachments()->count());
        $this->assertSame(2, $ocrSoap->attachments()->where('attachment_type', 'soap_form')->count());
        $this->assertSame(1, $ocrSoap->attachments()->where('attachment_type', 'ekg_image')->count());
        $this->assertSame(1, $ocrSoap->attachments()->where('attachment_type', 'clinical_image')->count());

        $patient = Patient::query()->firstOrFail();
        $this->post(route('doctor.soap.store'), [
            'patient_mode' => 'existing',
            'patient_id' => $patient->id,
            'exam_date' => now()->format('Y-m-d'),
            'department' => 'IGD dan Safir',
            'preferred_ppt_template_id' => $template1->id,
            'input_method' => 'manual',
            'action' => 'process_ai',
            'anamnesis_type' => 'Autoanamnesis',
            'chief_complaint' => 'Lemas seluruh badan.',
            'general_condition' => 'Lemah',
            'gcs' => '456',
            'blood_pressure' => '110/75',
            'heart_rate' => '98',
            'temperature' => '37.2',
            'diagnosis' => 'DM Hiperglikemi',
            'secondary_diagnoses' => 'ISK',
            'complication_diagnoses' => 'Tinea corporis',
            'therapy' => 'IV NaCl 0,9% 500ml',
        ])->assertRedirect();

        $createdSoap = SoapRecord::query()->latest('id')->firstOrFail();
        $this->assertSame(SoapRecord::STATUS_WAITING_REVIEW, $createdSoap->status);
        $this->assertSame($template1->id, $createdSoap->preferred_ppt_template_id);

        $this->get(route('doctor.soap.review', $createdSoap))->assertStatus(200);

        $this->post(route('doctor.soap.review.approve', $createdSoap), [
            'ai_generated_narrative' => $createdSoap->ai_generated_narrative,
            'notes' => 'Disetujui dalam uji fitur.',
        ])->assertRedirect(route('doctor.soap.review', $createdSoap));

        // Generate dengan template 24 slide & 15 slide
        foreach ($templates as $tpl) {
            $this->post(route('doctor.soap.generate-ppt', $createdSoap), [
                'ppt_template_id' => $tpl->id,
            ])->assertRedirect(route('doctor.soap.review', $createdSoap));

            $createdSoap->refresh();
            $this->assertSame($tpl->slide_count, $createdSoap->latestPptExport->slide_count);

            $exportPreview = $this->get(route('files.ppt-exports.preview', $createdSoap->latestPptExport))
                ->assertStatus(200)
                ->assertSee('Unduh File .pptx');

            if ($tpl->slide_count === 24) {
                $exportPreview->assertSee('Anamnesis');
            } else {
                $exportPreview->assertSee('Identitas Pasien');
            }

            $this->get(route('files.ppt-exports.download', $createdSoap->latestPptExport))
                ->assertStatus(200);
        }

        // Dokter lain (dr. Rina) harus ditolak (403) melihat maupun mempreview SOAP/PPTX milik dr. Andi
        $drRina = User::query()->where('email', 'dr.rina@rs-demo.local')->firstOrFail();
        $this->actingAs($drRina)
            ->get(route('doctor.soap.review', $createdSoap))
            ->assertStatus(403);
        $this->actingAs($drRina)
            ->get(route('files.ppt-exports.preview', $createdSoap->latestPptExport))
            ->assertStatus(403);
        // Admin dapat menghapus pasien beserta catatan SOAP terkait (soft delete)
        $adminUser = User::query()->where('email', 'admin@rs-demo.local')->firstOrFail();
        $this->actingAs($adminUser)
            ->delete(route('admin.patients.destroy', $patient))
            ->assertRedirect(route('admin.patients.index'));
        $this->assertSoftDeleted('patients', ['id' => $patient->id]);
        $this->assertSoftDeleted('soap_records', ['id' => $createdSoap->id]);
    }

    public function test_admin_can_save_unified_gemini_ai_and_ocr_api_key_and_test_connection(): void
    {
        $this->seed();

        $admin = User::query()->where('email', 'admin@rs-demo.local')->firstOrFail();

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'subjective' => 'Demam 2 hari',
                                'objective' => 'TD 120/80 mmHg',
                                'assessment' => 'Observasi febris',
                                'planning' => 'Rehidrasi oral',
                                'morning_report_narrative' => 'Ringkasan klinis terverifikasi.',
                                'missing_fields' => [],
                            ]),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.ai-settings.test-connection'), [
                'ai_provider' => 'gemini',
                'ai_model' => 'gemini-3.5-flash-lite',
                'ai_endpoint' => '',
                'ai_api_key' => 'AQ.TestUnifiedKey12345',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->actingAs($admin)
            ->put(route('admin.ai-settings.update'), [
                'ai_provider' => 'gemini',
                'ai_model' => 'gemini-3.5-flash-lite',
                'ai_endpoint' => '',
                'ai_api_key' => 'AQ.TestUnifiedKey12345',
                'ocr_provider' => 'gemini_vision',
                'ocr_model' => 'gemini-3.5-flash-lite',
                'ocr_endpoint' => '',
                'ocr_api_key' => '',
                'ai_system_prompt' => 'Prompt uji klinis',
                'soap_max_upload_mb' => 15,
                'ai_fallback_enabled' => '1',
            ])
            ->assertRedirect(route('admin.ai-settings.index'));

        $settings = app(SystemSettingService::class);
        $this->assertSame('gemini', $settings->get('ai_provider'));
        $this->assertSame('gemini_vision', $settings->get('ocr_provider'));
        $this->assertSame('AQ.TestUnifiedKey12345', $settings->resolveSecret('ai_api_key', 'ai_soap.ai.api_key'));
        $this->assertSame('', $settings->resolveSecret('ocr_api_key', 'ai_soap.ocr.api_key'));
        $this->assertSame(15, (int) $settings->get('soap_max_upload_mb'));
    }
}
