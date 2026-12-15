<?php

namespace Tests\Feature;

use App\Models\Patient;
use App\Models\PptExport;
use App\Models\PptTemplate;
use App\Models\SoapDetail;
use App\Models\SoapRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PptExportDeletionTest extends TestCase
{
    use RefreshDatabase;

    private function createSoapWithDetail(User $doctorUser, string $status = SoapRecord::STATUS_PPT_GENERATED): SoapRecord
    {
        $patient = Patient::factory()->create();

        $soap = SoapRecord::factory()->create([
            'doctor_id' => $doctorUser->doctor->id,
            'patient_id' => $patient->id,
            'created_by' => $doctorUser->id,
            'status' => $status,
            'approved_narrative' => 'Narasi Morning Report terverifikasi.',
            'approved_at' => now(),
            'approved_by' => $doctorUser->id,
        ]);

        SoapDetail::factory()->create([
            'soap_record_id' => $soap->id,
        ]);

        return $soap;
    }

    private function createStoredExport(SoapRecord $soap, User $actor, string $fileName, int $secondsOffset = 0): PptExport
    {
        $template = PptTemplate::query()->first();
        $path = 'ppt_exports/'.$fileName;
        Storage::disk('local')->put($path, 'fake-pptx-binary-content');

        $export = PptExport::query()->create([
            'soap_record_id' => $soap->id,
            'ppt_template_id' => $template?->id,
            'generated_by' => $actor->id,
            'file_name' => $fileName,
            'file_path' => $path,
            'file_size' => 25,
            'slide_count' => 15,
            'status' => 'completed',
        ]);

        if ($secondsOffset !== 0) {
            $timestamp = now()->addSeconds($secondsOffset);
            $export->forceFill([
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ])->save();
        }

        return $export;
    }

    public function test_doctor_can_delete_own_only_ppt_export_and_reverts_soap_status_to_approved(): void
    {
        Storage::fake('local');
        $this->seed();

        $doctorUser = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();
        $soap = $this->createSoapWithDetail($doctorUser);
        $export = $this->createStoredExport($soap, $doctorUser, 'MorningReport-Only.pptx');

        Storage::disk('local')->assertExists($export->file_path);

        $response = $this->actingAs($doctorUser)
            ->from(route('doctor.soap.review', $soap))
            ->delete(route('files.ppt-exports.destroy', $export));

        $response->assertRedirect(route('doctor.soap.review', $soap));
        $response->assertSessionHas('success', 'File presentasi MorningReport-Only.pptx berhasil dihapus.');

        $this->assertDatabaseMissing('ppt_exports', ['id' => $export->id]);
        Storage::disk('local')->assertMissing($export->file_path);

        $soap->refresh();
        $this->assertSame(SoapRecord::STATUS_APPROVED, $soap->status);
        $this->assertDatabaseHas('soap_revisions', [
            'soap_record_id' => $soap->id,
            'action' => 'ppt_deleted',
        ]);
    }

    public function test_deleting_one_of_multiple_ppt_exports_keeps_other_export_and_ppt_generated_status(): void
    {
        Storage::fake('local');
        $this->seed();

        $doctorUser = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();
        $soap = $this->createSoapWithDetail($doctorUser);
        $firstExport = $this->createStoredExport($soap, $doctorUser, 'MorningReport-First.pptx', -60);
        $secondExport = $this->createStoredExport($soap, $doctorUser, 'MorningReport-Second.pptx');

        $response = $this->actingAs($doctorUser)
            ->from(route('doctor.soap.show', $soap))
            ->delete(route('files.ppt-exports.destroy', $secondExport));

        $response->assertRedirect(route('doctor.soap.show', $soap));
        $response->assertSessionHas('success', 'File presentasi MorningReport-Second.pptx berhasil dihapus.');

        $this->assertDatabaseMissing('ppt_exports', ['id' => $secondExport->id]);
        Storage::disk('local')->assertMissing($secondExport->file_path);

        $this->assertDatabaseHas('ppt_exports', ['id' => $firstExport->id]);
        Storage::disk('local')->assertExists($firstExport->file_path);

        $soap->refresh();
        $this->assertSame(SoapRecord::STATUS_PPT_GENERATED, $soap->status);
        $this->assertSame($firstExport->id, $soap->latestPptExport?->id);
    }

    public function test_other_doctor_cannot_delete_another_doctors_ppt_export(): void
    {
        Storage::fake('local');
        $this->seed();

        $owner = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();
        $otherDoctor = User::query()->where('email', 'dr.rina@rs-demo.local')->firstOrFail();
        $soap = $this->createSoapWithDetail($owner);
        $export = $this->createStoredExport($soap, $owner, 'MorningReport-Protected.pptx');

        $this->actingAs($otherDoctor)
            ->delete(route('files.ppt-exports.destroy', $export))
            ->assertForbidden();

        $this->assertDatabaseHas('ppt_exports', ['id' => $export->id]);
        Storage::disk('local')->assertExists($export->file_path);
    }

    public function test_admin_can_delete_any_doctors_ppt_export_and_views_show_delete_buttons(): void
    {
        Storage::fake('local');
        $this->seed();

        $admin = User::query()->where('email', 'admin@rs-demo.local')->firstOrFail();
        $doctorUser = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();
        $soap = $this->createSoapWithDetail($doctorUser);
        $export = $this->createStoredExport($soap, $doctorUser, 'MorningReport-Visible.pptx');

        $destroyUrl = route('files.ppt-exports.destroy', $export);

        $this->actingAs($doctorUser)
            ->get(route('doctor.soap.index'))
            ->assertOk()
            ->assertSee($destroyUrl, false)
            ->assertSee('Hapus PPT')
            ->assertDontSee('delete-ppt');

        $this->actingAs($doctorUser)
            ->get(route('doctor.soap.review', $soap))
            ->assertOk()
            ->assertSee($destroyUrl, false)
            ->assertSee('Hapus PPT')
            ->assertSee('Riwayat File PPTX (1 file)');

        $this->actingAs($doctorUser)
            ->get(route('doctor.soap.show', $soap))
            ->assertOk()
            ->assertSee($destroyUrl, false)
            ->assertSee('Riwayat File PPTX')
            ->assertSee('Hapus PPT');

        $this->actingAs($admin)
            ->get(route('admin.soap-records.index'))
            ->assertOk()
            ->assertSee($destroyUrl, false)
            ->assertSee('Hapus PPT');

        $this->actingAs($admin)
            ->get(route('admin.soap-records.show', $soap))
            ->assertOk()
            ->assertSee($destroyUrl, false)
            ->assertSee('Riwayat File PPTX')
            ->assertSee('Hapus PPT');

        $response = $this->actingAs($admin)
            ->from(route('admin.soap-records.show', $soap))
            ->delete($destroyUrl);

        $response->assertRedirect(route('admin.soap-records.show', $soap));
        $response->assertSessionHas('success', 'File presentasi MorningReport-Visible.pptx berhasil dihapus.');

        $this->assertDatabaseMissing('ppt_exports', ['id' => $export->id]);
        Storage::disk('local')->assertMissing($export->file_path);
    }
}
