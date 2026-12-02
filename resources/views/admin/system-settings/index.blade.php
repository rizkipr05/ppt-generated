<x-layouts.app title="Pengaturan Sistem" subtitle="Identitas resmi rumah sakit dan preferensi Morning Report">
    <x-card title="Profil Rumah Sakit">
        <form method="POST" action="{{ route('admin.system-settings.update') }}" enctype="multipart/form-data" class="space-y-4">
            @csrf
            @method('PUT')

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="saas-label">Nama Resmi Rumah Sakit *</label>
                    <input type="text" name="hospital_name" value="{{ old('hospital_name', $hospital['hospital_name']) }}" required class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Judul Default Morning Report *</label>
                    <input type="text" name="hospital_report_title" value="{{ old('hospital_report_title', $hospital['hospital_report_title']) }}" required class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Departemen Default *</label>
                    <input type="text" name="hospital_default_department" value="{{ old('hospital_default_department', $hospital['hospital_default_department']) }}" required class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Logo Rumah Sakit (PNG/JPG)</label>
                    <input type="file" name="hospital_logo" accept=".png,.jpg,.jpeg" class="saas-input text-xs">
                </div>
            </div>

            <div>
                <label class="saas-label">Alamat Rumah Sakit</label>
                <textarea name="hospital_address" rows="2" class="saas-input">{{ old('hospital_address', $hospital['hospital_address']) }}</textarea>
            </div>

            @if($hospital['hospital_logo_path'])
                <div class="flex items-center gap-3 p-3 rounded-[10px] border border-[#E2E8F0] bg-[#F8FAFC]">
                    <img src="{{ route('files.hospital-logo') }}" alt="Logo Rumah Sakit" class="w-12 h-12 object-contain rounded">
                    <span class="text-xs text-slate-600">Logo rumah sakit aktif tersimpan secara privat.</span>
                </div>
            @endif

            <div class="pt-3 flex justify-end border-t border-[#E2E8F0]">
                <button type="submit" class="btn-primary">
                    <i data-lucide="save" class="w-4 h-4"></i> Simpan Pengaturan Sistem
                </button>
            </div>
        </form>
    </x-card>
</x-layouts.app>
