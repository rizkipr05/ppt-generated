<x-layouts.app title="Edit Info Template" subtitle="Perbarui nama tampilan, instansi, atau keterangan template">
    <x-card title="{{ $pptTemplate->name }} ({{ $pptTemplate->slide_count }} Slide)">
        <form method="POST" action="{{ route('admin.ppt-templates.update', $pptTemplate) }}" class="space-y-4">
            @csrf
            @method('PUT')
            <div>
                <label class="saas-label">Nama Template *</label>
                <input type="text" name="name" value="{{ old('name', $pptTemplate->name) }}" required class="saas-input">
            </div>
            <div>
                <label class="saas-label">Nama Rumah Sakit / Instansi</label>
                <input type="text" name="hospital_name" value="{{ old('hospital_name', $pptTemplate->hospital_name) }}" class="saas-input">
            </div>
            <div>
                <label class="saas-label">Deskripsi</label>
                <textarea name="description" rows="2" class="saas-input">{{ old('description', $pptTemplate->description) }}</textarea>
            </div>
            <div class="pt-3 flex justify-end gap-2 border-t border-[#E2E8F0]">
                <a href="{{ route('admin.ppt-templates.index') }}" class="btn-secondary text-xs">Kembali</a>
                <button type="submit" class="btn-primary text-xs">Simpan Perubahan</button>
            </div>
        </form>
    </x-card>
</x-layouts.app>
