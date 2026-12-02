<x-layouts.app title="Edit Template PowerPoint" subtitle="Perbarui metadata atau ganti file template PPTX">
    <x-card title="Edit Template: {{ $pptTemplate->name }}">
        <form method="POST" action="{{ route('admin.ppt-templates.update', $pptTemplate) }}" enctype="multipart/form-data" class="space-y-4">
            @csrf
            @method('PUT')
            <div>
                <label class="saas-label">Nama Template *</label>
                <input type="text" name="name" value="{{ old('name', $pptTemplate->name) }}" required class="saas-input">
            </div>
            <div>
                <label class="saas-label">Nama Rumah Sakit</label>
                <input type="text" name="hospital_name" value="{{ old('hospital_name', $pptTemplate->hospital_name) }}" class="saas-input">
            </div>
            <div>
                <label class="saas-label">Deskripsi</label>
                <textarea name="description" rows="2" class="saas-input">{{ old('description', $pptTemplate->description) }}</textarea>
            </div>
            <div>
                <label class="saas-label">Ganti File Template (.pptx) — Opsional</label>
                <input type="file" name="template_file" accept=".pptx" class="saas-input text-xs">
                <p class="mt-1 text-xs text-slate-500">File saat ini: <strong>{{ $pptTemplate->file_name }}</strong> ({{ $pptTemplate->slide_count }} slide)</p>
            </div>
            <div class="pt-3 flex justify-end gap-2 border-t border-[#E2E8F0]">
                <a href="{{ route('admin.ppt-templates.index') }}" class="btn-secondary">Kembali</a>
                <button type="submit" class="btn-primary">Simpan Perubahan</button>
            </div>
        </form>
    </x-card>
</x-layouts.app>
